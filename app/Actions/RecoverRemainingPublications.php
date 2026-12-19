<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\PublicationTaskStatus as Status;
use App\Models\PublicationTask;
use App\Models\VkLoopStory;
use App\Models\VkProduct;
use App\Services\Posting\Recovery\RemainingPublicationReview;
use App\Services\Posting\Recovery\RemainingPublications;
use DomainException;
use Illuminate\Support\Facades\DB;

final class RecoverRemainingPublications
{
    public function __construct(private readonly RemainingPublicationReview $review) {}

    /** Отправку выполняет штатный диспетчер после фиксации транзакции. */
    public function execute(?int $id, array $options, ?string $confirmation = null): array
    {
        if (($id === null && $options) || ($confirmation !== null && ! $options)) {
            throw new DomainException('Для применения нужны одна публикация и решения по всем её незавершённым задачам.');
        }
        $plans = RemainingPublications::plans($id);
        $apply = $confirmation !== null;

        return DB::transaction(function () use ($plans, $options, $confirmation, $apply): array {
            $rows = [];
            $code = null;
            foreach ($plans as $plan) {
                $choices = RemainingPublications::decisions($plan, $options);
                $row = ['publication' => $plan['id'], 'offer' => $plan['offer'], 'agent' => $plan['agent'],
                    'tasks' => $plan['targets'], 'photos_from' => $plan['source'], 'photos' => $plan['count'],
                    'actions' => array_diff_key($choices, ['profile' => true])];
                try {
                    $check = $this->review->inspect($plan, $choices, $apply);
                } catch (DomainException $e) {
                    if ($options) {
                        throw $e;
                    }
                    $rows[] = $row + ['blocked' => $e->getMessage()];

                    continue;
                }
                $row['steps'] = $check['tasks']->map(fn (PublicationTask $task) => [
                    'task' => $task->id, 'type' => $task->type->value, 'status' => $task->status->value,
                    'decision' => $this->decisionLabel($task, $choices),
                ])->all();
                $rows[] = $row;
                if (! $choices) {
                    continue;
                }
                $code = $check['fingerprint'];
                if (! $apply) {
                    continue;
                }
                if (! hash_equals($code, $confirmation)) {
                    throw new DomainException('Данные или решения изменились. Повторите предпросмотр.');
                }
                $audit = $check['review'] + ['preview' => $code, 'reviewed_at' => now()->toIso8601String()];
                [$first, $second] = array_pad($check['tasks']->all(), 2, null);
                if ($plan['channel'] === 'ok') {
                    $this->recoverOk($first, $second, $choices, $audit);
                } else {
                    $this->recoverVk($first, $second, $choices, $audit, $plan);
                }
            }

            return ['mode' => $apply ? 'apply' : 'preview', 'publications' => $rows,
                'confirmation' => $apply ? null : $code];
        }, 3);
    }

    private function decisionLabel(PublicationTask $task, array $choices): string
    {
        if (! $choices) {
            return 'Нужна сверка на площадке';
        }

        return match ($task->type->value) {
            'ok_post' => match ($choices['post']) {
                'skip' => 'Отменить без отправки',
                'send' => 'Создать пост',
                default => 'Привязать найденный пост',
            },
            'ok_moment' => $choices['moment'] === 'send' ? 'Выпустить Момент после подтверждения поста' : 'Отменить без отправки',
            'vk_loop_story' => $choices['story'] === 'skip' ? 'Отменить без отправки' : 'Пропустить старый выпуск и назначить будущий цикл',
            'vk_create_product' => ! $choices['groups'] ? 'Отменить без отправки'
                : 'Создать товаров — '.count(array_keys($choices['groups'], 'missing', true))
                    .', привязать — '.count(array_filter($choices['groups'], 'is_int')),
        };
    }

    private function recoverOk(PublicationTask $post, PublicationTask $moment, array $choices, array $audit): void
    {
        $state = match ($choices['post']) {
            'skip' => Status::CANCELLED,
            'send' => Status::PENDING,
            default => Status::SUCCESS,
        };
        if ($state === Status::SUCCESS) {
            $post->external_id = $choices['post'];
        }
        $this->save($post, $state, $audit + ['action' => $state === Status::SUCCESS ? 'link' : $choices['post']]);
        $this->save($moment, $choices['moment'] === 'skip' ? Status::CANCELLED
            : ($state === Status::SUCCESS ? Status::PENDING : Status::WAITING), $audit + ['action' => $choices['moment']]);
    }

    private function recoverVk(PublicationTask $story, ?PublicationTask $product, array $choices, array $audit, array $plan): void
    {
        $schedule = $choices['story'] !== 'skip';
        if ($schedule) {
            VkLoopStory::create([
                'offer_id' => $plan['offer'], 'task_id' => $story->id, 'is_active' => true,
                'last_published_at' => null, 'next_attempt_at' => $choices['story'].' 10:00:00',
            ]);
        }
        $this->save($story, $schedule ? Status::SKIPPED : Status::CANCELLED, $audit + ['action' => $choices['story']]);
        if (! $product) {
            return;
        }

        $groups = $choices['groups'];
        foreach ($groups as $group => $external) {
            if ($external !== 'missing') {
                VkProduct::create([
                    'offer_id' => $plan['offer'], 'agent_id' => $plan['agent'], 'task_id' => $product->id,
                    'group_id' => $group, 'product_id' => $external, 'is_archived' => false,
                ]);
            }
        }
        $pending = in_array('missing', $groups, true);
        $this->save($product, ! $groups ? Status::CANCELLED : ($pending ? Status::PENDING : Status::SUCCESS),
            $audit + ['groups' => $groups]);
    }

    private function save(PublicationTask $task, Status $state, array $audit): void
    {
        $task->result = ['recovery' => $audit + ['previous_status' => $task->status->value]];
        $task->status = $state;
        $task->error = match ($state) {
            Status::CANCELLED => 'Устаревшее действие отменено после сверки без отправки.',
            Status::SKIPPED => 'Старый выпуск пропущен. Запланирован следующий выпуск истории.',
            default => null,
        };
        if (! $task->save()) {
            throw new DomainException("Не удалось сохранить решение по задаче №{$task->id}.");
        }
    }
}
