<?php

declare(strict_types=1);

namespace App\Services\Posting\Recovery;

use App\Enums\PostingChannel;
use App\Models\Offer;
use App\Models\PublicationTask;
use App\Services\Ok\OkProfilePublisher;
use App\Services\Ok\OkPublicationAccess;
use App\Services\Ok\UnconfirmedOkPublication;
use App\Services\Posting\ChannelGroupDirectory;
use App\Services\Posting\ChannelRegistry;
use App\Services\Posting\PostingTaskGate;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class RemainingPublicationReview
{
    public function __construct(
        private readonly ChannelRegistry $channels,
        private readonly PostingTaskGate $gate,
        private readonly ChannelGroupDirectory $directory,
        private readonly OkProfilePublisher $publisher,
    ) {}

    public function inspect(array $plan, array $choices, bool $lock): array
    {
        $id = $plan['id'];
        $run = DB::table('publications')->where('id', $id)->when($lock, fn ($q) => $q->lockForUpdate())->first();
        if (! $run || $run->offer_id !== $plan['offer'] || $run->channel !== $plan['channel']
            || $run->scenario !== $plan['scenario'] || $run->state !== 'tasks'
            || substr((string) $run->created_at, 0, 10) !== sprintf('2026-12-%02d', $plan['day'])) {
            throw new DomainException("Публикация №{$id} расходится со сверкой.");
        }
        $tasks = PublicationTask::where('publication_id', $id)->orderBy('id')
            ->when($lock, fn ($q) => $q->lockForUpdate())->get()->keyBy('id');
        $this->checkTasks($plan, $tasks);
        RecoveryQueue::ensureEmptyFor($plan['targets']);

        $offer = Offer::whereKey($run->offer_id)->when($lock, fn ($q) => $q->lockForUpdate())->firstOrFail();
        $media = RecoveryMedia::inspect($offer, $plan, $lock);
        $evidence = $run->channel === 'ok'
            ? $this->ok($offer, $tasks, $choices, $lock)
            : $this->vk($offer, $tasks, $plan, $choices, $lock);
        $snapshot = ['remaining-2026-12-19-v1', app()->environment(), DB::connection()->getDatabaseName(),
            $plan, $choices, $run, $tasks->map(fn ($task) => $task->getRawOriginal())->all(), $media['digest'], $evidence];
        $fingerprint = hash_hmac('sha256', serialize($snapshot), (string) config('app.key'));

        return [
            'tasks' => $tasks->only($plan['targets'])->values(),
            'fingerprint' => $fingerprint,
            'review' => ['source' => $plan['source'], 'media' => $media['digest']] + $evidence,
        ];
    }

    private function checkTasks(array $plan, Collection $tasks): void
    {
        $targets = $plan['targets'];
        $first = $targets[0];
        $ok = $plan['channel'] === 'ok';
        $types = $ok ? ['ok_post', 'ok_moment']
            : ['vk_upload_images', 'vk_post', 'vk_repost', 'vk_loop_story', 'vk_comment', 'vk_create_product'];
        $start = $ok ? $first : $first - 3;
        if ($tasks->keys()->all() !== range($start, $start + count($types) - 1)
            || DB::table('publication_tasks')->whereIn('dependent_task_id', $targets)->whereNotIn('id', $targets)->exists()) {
            throw new DomainException('Состав задач или зависимости изменились.');
        }
        foreach ($tasks as $id => $task) {
            $type = $types[$id - $start];
            $parent = match ($type) {
                'ok_post', 'vk_upload_images' => null,
                'ok_moment', 'vk_post' => $start,
                default => $start + 1,
            };
            $target = in_array($id, $targets, true);
            $status = $target ? ($type === 'ok_moment' ? 'waiting' : 'failed') : 'success';
            if ($task->getRawOriginal('type') !== $type || $task->dependent_task_id !== $parent
                || $task->getRawOriginal('status') !== $status || PublicationTask::hasUnconfirmedResult($task->result)
                || ($ok && ($task->operation !== substr($type, 3) || $task->action_key !== $task->operation || $task->destination !== 'profile'))
                || ($target && ($task->external_id !== null || ! empty($task->result)
                    || ! $task->updated_at || $task->getRawOriginal('updated_at') >= DecemberCancellationPlan::CUTOFF))) {
                throw new DomainException("Задача №{$id} уже обработана или требует новой сверки.");
            }
        }
    }

    private function ok(Offer $offer, Collection $tasks, array $choices, bool $lock): array
    {
        $other = DB::table('publication_tasks as t')->join('publications as p', 'p.id', '=', 't.publication_id')
            ->join('offers as o', 'o.id', '=', 'p.offer_id')->where('p.channel', 'ok')->whereNotIn('t.id', $tasks->keys())
            ->whereIn('t.type', ['ok_post', 'ok_moment'])->where('o.code', $offer->code);
        if ($other->when($lock, fn ($q) => $q->lockForUpdate())->first(['t.id'])) {
            throw new DomainException('Найдены другие публикации ОК по этому объекту.');
        }
        $post = $tasks->first();
        $moment = $tasks->last();
        try {
            $receipt = $this->publisher->receipt($offer, $post->idempotency_key ?? "publication-task:{$post->id}");
            $child = $this->publisher->receipt($offer, $moment->idempotency_key ?? "publication-task:{$moment->id}");
        } catch (UnconfirmedOkPublication) {
            throw new DomainException('Есть неподтверждённая отправка ОК. Требуется проверка.');
        }
        if ($child !== null || ($receipt !== null && ($choices['post'] ?? null) !== $receipt)) {
            throw new DomainException('Найдено подтверждение ОК. Сверьте внешний номер перед привязкой.');
        }
        if (! $choices || $choices['post'] === 'skip') {
            return [];
        }

        $profile = DB::table('ok_accounts')->where('agent_id', $offer->agent_id)
            ->when($lock, fn ($q) => $q->lockForUpdate())->value('profile_id');
        if ((string) $profile !== $choices['profile']
            || $this->channels->unavailableReason('ok', $offer->agent)
            || ($choices['post'] === 'send' && $this->gate->reason($post))
            || ($choices['moment'] === 'send' && (new OkPublicationAccess)->reason($moment))) {
            throw new DomainException('Проверьте профиль и доступ к выбранным действиям ОК.');
        }
        if ($choices['post'] !== 'send' && DB::table('publication_tasks')->where('type', 'ok_post')
            ->where('external_id', $choices['post'])->when($lock, fn ($q) => $q->lockForUpdate())->first(['id'])) {
            throw new DomainException('Пост ОК уже привязан к другой задаче.');
        }

        return ['profile_hash' => RecoveryMedia::profileHash($offer), 'receipt_verified' => $receipt !== null];
    }

    private function vk(Offer $offer, Collection $tasks, array $plan, array $choices, bool $lock): array
    {
        $ids = DB::table('offers')->where('code', $offer->code)->pluck('id');
        $postTask = $tasks->get($plan['targets'][0] - 2);
        $posts = DB::table('vk_posts')->whereIn('offer_id', $ids)->orWhere('task_id', $postTask->id)
            ->orderBy('id')->when($lock, fn ($q) => $q->lockForUpdate())->get();
        $post = $posts->first();
        if ($posts->count() !== 1 || $post->task_id !== $postTask->id || $post->offer_id !== $offer->id
            || $post->post_id <= 0 || (string) $post->id !== (string) $postTask->external_id
            || DB::table('vk_loop_stories')->whereIn('offer_id', $ids)->orWhereIn('task_id', $plan['targets'])
                ->when($lock, fn ($q) => $q->lockForUpdate())->first(['id'])) {
            throw new DomainException('Проверьте исходный пост и уже существующие циклы ВК.');
        }
        $products = DB::table('vk_products')->whereIn('offer_id', $ids)->orWhereIn('task_id', $plan['targets'])
            ->orderBy('id')->when($lock, fn ($q) => $q->lockForUpdate())->get();
        if ($plan['id'] === 96) {
            if ($products->count() !== 4 || $products->pluck('group_id')->unique()->count() !== 4
                || $products->contains(fn ($p) => $p->task_id !== 487 || $p->offer_id !== $offer->id
                    || $p->agent_id !== $offer->agent_id || $p->is_archived || $p->product_id <= 0)) {
                throw new DomainException('Состав четырёх сохранённых товаров изменился.');
            }
        } elseif ($products->isNotEmpty()) {
            throw new DomainException('В базе уже есть товар для этого объекта.');
        }

        if ($choices && ($choices['story'] !== 'skip' || $choices['groups'])) {
            if ($this->gate->reason($tasks->get($plan['targets'][0]))
                || (int) $offer->agent?->vkUser?->vk_user_id !== (int) $post->owner_id) {
                throw new DomainException('Проверьте доступ и владельца поста ВК.');
            }
            $allowed = $this->directory->idsFor(PostingChannel::VK, $offer->city());
            foreach ($choices['groups'] as $group => $product) {
                if (! in_array($group, $allowed, true)
                    || ($product !== 'missing' && DB::table('vk_products')->where('group_id', $group)
                        ->where('product_id', $product)->when($lock, fn ($q) => $q->lockForUpdate())->first(['id']))) {
                    throw new DomainException('Группа недоступна или товар уже привязан.');
                }
            }
        }

        return [
            'wall' => $post->owner_id.'_'.$post->post_id,
            'prior_products' => hash('sha256', serialize($products->all())),
        ];
    }
}
