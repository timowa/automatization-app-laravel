<?php

declare(strict_types=1);

namespace App\Services\Posting\Recovery;

use App\Models\PublicationTask;
use App\Services\OfferSnapshots;
use DomainException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class DecemberCancellationReview
{
    /** @return array{tasks: Collection, completed: int, fingerprint: string} */
    public function inspect(array $plans, bool $lock): array
    {
        $pubIds = array_keys($plans);
        $targetIds = collect($plans)->flatMap(fn ($plan) => array_keys($plan['targets']))->all();
        $runs = $this->table('publications', $lock)->whereIn('id', $pubIds)->get()->keyBy('id');
        $tasks = PublicationTask::query()->whereIn('publication_id', $pubIds)
            ->when($lock, fn ($q) => $q->lockForUpdate())->orderBy('id')->get()->keyBy('id');
        $ledger = DB::table('publication_task_cancellations')->whereIn('task_id', $targetIds)
            ->when($lock, fn ($q) => $q->lockForUpdate())->orderBy('task_id')->get()->keyBy('task_id');

        $pending = collect();
        $snapshot = [DecemberCancellationPlan::REVIEW, app()->environment(), DB::connection()->getDatabaseName(), $plans];
        foreach ($plans as $id => $plan) {
            $run = $runs->get($id);
            if (! $run || $run->offer_id !== $plan['offer'] || $run->channel !== 'vk'
                || $run->state !== 'tasks' || $run->scenario !== $plan['scenario']
                || substr((string) $run->created_at, 0, 10) !== sprintf('2026-12-%02d', $plan['day'])) {
                throw new DomainException("Публикация №{$id} отсутствует или не соответствует сверке.");
            }

            $members = $tasks->whereStrict('publication_id', $id);
            if ($members->keys()->all() !== $plan['ids']) {
                throw new DomainException("Изменился состав публикации №{$id}.");
            }

            $done = $ledger->only(array_keys($plan['targets']));
            if ($done->isNotEmpty() && $done->count() !== count($plan['targets'])) {
                throw new DomainException("Неполная история отмены публикации №{$id}.");
            }

            foreach ($members as $taskId => $task) {
                $expected = $plan['targets'][$taskId] ?? null;
                if (! $expected) {
                    if ($task->getRawOriginal('status') !== 'success') {
                        throw new DomainException("Изменилось успешное действие №{$taskId}.");
                    }

                    continue;
                }

                [$type, $status, $parent] = $expected;
                $record = $done->get($taskId);
                if ($task->getRawOriginal('type') !== $type || $task->dependent_task_id !== $parent
                    || $task->getRawOriginal('status') !== ($record ? 'cancelled' : $status)
                    || $task->getRawOriginal('external_id') !== null || $task->getRawOriginal('result') !== null) {
                    throw new DomainException("У задачи №{$taskId} изменились тип, связь, статус или результат.");
                }

                if ($record) {
                    if ($record->review !== DecemberCancellationPlan::REVIEW || $record->publication_id !== $id
                        || $record->offer_id !== $run->offer_id || $record->type !== $type
                        || $record->previous_status !== $status || $record->dependent_task_id !== $parent
                        || $record->reason !== $task->error) {
                        throw new DomainException("История отмены задачи №{$taskId} расходится с базой.");
                    }

                    continue;
                }

                $updated = $task->getRawOriginal('updated_at');
                if (! $updated || $updated >= DecemberCancellationPlan::CUTOFF) {
                    throw new DomainException("Задача №{$taskId} обновлялась после исходного среза или не имеет даты.");
                }

                $pending->put($taskId, $task);
            }

            if ($done->isEmpty()) {
                $snapshot[] = [$run, $members->map(fn ($task) => $task->getRawOriginal())->all(),
                    $this->checkOffer($id, $plan, $members, $lock)];
            }
        }

        $ids = $pending->keys()->all();
        if ($ids) {
            $extra = $this->table('publication_tasks', $lock)->whereIn('dependent_task_id', $ids)
                ->whereNotIn('id', $ids)->first(['id']);
            if ($extra) {
                throw new DomainException("Обнаружена дополнительная зависимая задача №{$extra->id}.");
            }
            $this->checkQueue($ids);
        }

        return [
            'tasks' => $pending,
            'completed' => $ledger->count(),
            'fingerprint' => hash_hmac('sha256', serialize($snapshot), (string) config('app.key')),
        ];
    }

    private function checkOffer(int $id, array $plan, Collection $members, bool $lock): array
    {
        $offer = $this->table('offers', $lock)->where('id', $plan['offer'])->first(['id', 'code']);
        if (! $offer || blank($offer->code)) {
            throw new DomainException("Нет объекта публикации №{$id}.");
        }

        $history = $this->table('offers', $lock)->where('code', $offer->code)->get([
            'id', 'code', 'offer_id', 'agent_id', 'status', 'stage', 'price', 'deal', 'is_draft', 'posting_pending', 'skip_reason',
        ])->keyBy('id');
        $source = $history->get($plan['offer']);
        $latest = OfferSnapshots::accepted()->where('snapshot.code', $offer->code)->max('snapshot.id');
        $current = $history->get($latest);
        if (! $source || ! $current || $source->agent_id !== $plan['agent'] || $current->agent_id !== $plan['agent']
            || $source->status !== ($plan['scenario'] === 'rent_out' ? 3 : 1)
            || $source->offer_id !== $current->offer_id || $history->last()->id !== $plan['latest']
            || $latest !== $plan['accepted'] || $current->status !== (in_array($latest, [62, 193], true) ? 3 : 1)
            || $history->contains('posting_pending', true) || $source->is_draft || $current->is_draft) {
            throw new DomainException("Снимки объекта публикации №{$id} изменились или ещё обрабатываются.");
        }

        $offers = $history->keys()->all();
        $targets = array_keys($plan['targets']);
        foreach (['vk_products', 'vk_loop_stories'] as $table) {
            if ($this->table($table, $lock)->whereIn('offer_id', $offers)->orWhereIn('task_id', $targets)->first(['id'])) {
                throw new DomainException("Для публикации №{$id} найден товар или цикл. Нужна повторная сверка.");
            }
        }

        $partial = count($targets) < count($plan['ids']);
        $posts = $this->table('vk_posts', $lock)->whereIn('offer_id', $partial ? [$source->id] : $offers)
            ->orWhereIn('task_id', $plan['ids'])->get(['id', 'task_id', 'offer_id', 'post_id', 'owner_id']);
        $parent = $plan['ids'][1];
        $confirmedParent = $posts->count() === 1 && $posts->first()->task_id === $parent
            && $posts->first()->offer_id === $source->id && $posts->first()->post_id > 0
            && $members->get($parent)->getRawOriginal('type') === 'vk_post';
        if ($partial ? ! $confirmedParent : $posts->isNotEmpty()) {
            throw new DomainException("Посты публикации №{$id} расходятся со сверкой.");
        }

        $images = $this->table('offer_images', $lock)->whereIn('offer_id', $offers)->get(['id', 'offer_id', 'media_id', 'original_url']);

        return [$history->all(), $posts->all(), $images->all()];
    }

    private function table(string $table, bool $lock): Builder
    {
        return DB::table($table)->when($lock, fn ($q) => $q->lockForUpdate())->orderBy('id');
    }

    private function checkQueue(array $ids): void
    {
        // Не десериализуем задания и не выводим их содержимое. Учитываем также отложенные повторы.
        $queue = config('queue.connections.database');
        $jobs = DB::connection($queue['connection'])->table($queue['table'])->where('payload', 'like', '%taskId%');
        foreach ($jobs->select('payload')->cursor() as $row) {
            $command = json_decode($row->payload, true)['data']['command'] ?? '';
            if (is_string($command) && preg_match('/taskId";i:(\d+);/', $command, $match)
                && in_array((int) $match[1], $ids, true)) {
                throw new DomainException("В очереди есть задание для задачи №{$match[1]}.");
            }
        }
    }
}
