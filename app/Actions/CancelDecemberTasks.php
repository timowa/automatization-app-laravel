<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\PublicationTaskStatus;
use App\Services\Posting\Recovery\DecemberCancellationPlan;
use App\Services\Posting\Recovery\DecemberCancellationReview;
use DomainException;
use Illuminate\Support\Facades\DB;

final class CancelDecemberTasks
{
    public function __construct(private readonly DecemberCancellationReview $review) {}

    /** Без кода предпросмотра выполняются только SELECT. */
    public function execute(?int $publicationId, ?string $confirmation = null): array
    {
        $plans = DecemberCancellationPlan::publications($publicationId);

        return DB::transaction(function () use ($plans, $confirmation): array {
            $apply = $confirmation !== null;
            $review = $this->review->inspect($plans, $apply);
            $tasks = $review['tasks'];
            $fingerprint = $review['fingerprint'];
            if ($apply && $tasks->isNotEmpty() && ! hash_equals($fingerprint, $confirmation)) {
                throw new DomainException('Код не совпадает. Повторите предпросмотр для выбранных публикаций.');
            }

            $rows = [];
            $audit = [];
            $now = now();
            foreach ($tasks as $task) {
                $plan = $plans[$task->publication_id];
                $rows[] = $row = [
                    'publication_id' => $task->publication_id,
                    'offer_id' => $plan['offer'],
                    'task_id' => $task->id,
                    'type' => $task->type->value,
                    'dependent_task_id' => $task->dependent_task_id,
                    'previous_status' => $task->status->value,
                    'reason' => $plan['reason'],
                ];
                if ($apply) {
                    $audit[] = $row + [
                        'previous_error' => $task->error,
                        'previous_updated_at' => $task->getRawOriginal('updated_at'),
                        'review' => DecemberCancellationPlan::REVIEW,
                        'preview_hash' => $fingerprint,
                        'cancelled_at' => $now,
                    ];
                }
            }

            if ($audit) {
                foreach (array_chunk($audit, 50) as $chunk) {
                    DB::table('publication_task_cancellations')->insert($chunk);
                }
                foreach ($tasks as $task) {
                    $task->status = PublicationTaskStatus::CANCELLED;
                    $task->error = $plans[$task->publication_id]['reason'];
                    if (! $task->save()) {
                        throw new DomainException("Не удалось отменить задачу №{$task->id}.");
                    }
                }
            }

            return [
                'mode' => $apply ? 'apply' : 'preview',
                'selected' => count($rows) + $review['completed'],
                'already_cancelled' => $review['completed'],
                'would_cancel' => $apply ? 0 : count($rows),
                'changed' => count($audit),
                'confirmation' => ! $apply && $rows ? $fingerprint : null,
                'tasks' => $rows,
            ];
        }, 3);
    }
}
