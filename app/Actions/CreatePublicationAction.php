<?php

declare(strict_types=1);

namespace App\Actions;

use App\DTO\PublicationPlan;
use App\Enums\PublicationTaskStatus;
use App\Models\Publication;

final class CreatePublicationAction
{
    /** Вызывается в транзакции планирования под блокировкой снимка объекта. */
    public function execute(Publication $publication, PublicationPlan $plan, ?string $reason = null): void
    {
        $ids = [];
        foreach ($plan->actions as $action) {
            $parentId = $action->parent === null ? null : $ids[$action->parent];
            $task = $publication->tasks()->create([
                'type' => $action->type,
                'status' => $parentId === null ? PublicationTaskStatus::PENDING : PublicationTaskStatus::WAITING,
                'action_key' => $action->key,
                'operation' => $action->operation,
                'destination' => $action->destination,
                'dependent_task_id' => $parentId,
            ]);
            $ids[$action->key] = $task->id;
        }

        $publication->update([
            'metadata' => [...($publication->metadata ?? []), 'expected_actions' => array_column($plan->actions, 'key')],
            'scenario' => $plan->scenario,
            'state' => 'tasks',
            'reason' => $reason,
        ]);
    }
}
