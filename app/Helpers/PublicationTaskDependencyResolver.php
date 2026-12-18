<?php

declare(strict_types=1);

namespace App\Helpers;

use App\Enums\PublicationTaskStatus;
use App\Models\PublicationTask;
use App\Services\PublicationTaskErrorPresenter;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class PublicationTaskDependencyResolver
{
    public function release(int $completedTaskId): void
    {
        $parent = PublicationTask::find($completedTaskId);
        if ($parent?->status === PublicationTaskStatus::SUCCESS) {
            $this->reconcile($parent->publication_id, $completedTaskId);
        }
    }

    public function cancelBranch(PublicationTask $root, string $reason): void
    {
        DB::transaction(function () use ($root, $reason): void {
            $tasks = PublicationTask::where('publication_id', $root->publication_id)
                ->orderBy('id')->lockForUpdate()->get();
            $children = $tasks->groupBy('dependent_task_id');
            $pending = [$tasks->firstWhere('id', $root->id)];
            while ($task = array_pop($pending)) {
                if (! in_array($task->status, [
                    PublicationTaskStatus::WAITING, PublicationTaskStatus::PENDING, PublicationTaskStatus::QUEUED,
                ], true) && ! ($task->is($root) && $task->status === PublicationTaskStatus::PROCESSING)) {
                    continue;
                }
                $task->update(['status' => PublicationTaskStatus::CANCELLED, 'error' => $reason]);
                foreach ($children->get($task->id, []) as $child) {
                    $pending[] = $child;
                }
            }
        }, 3);
    }

    public function reconcile(int $publicationId, ?int $parentId = null): void
    {
        DB::transaction(function () use ($publicationId, $parentId): void {
            $tasks = PublicationTask::where('publication_id', $publicationId)
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            foreach ($tasks as $task) {
                if (! $task->dependent_task_id || ($parentId !== null && $task->dependent_task_id !== $parentId)
                    || ! in_array($task->status, [PublicationTaskStatus::WAITING, PublicationTaskStatus::PENDING], true)) {
                    continue;
                }

                $next = $this->blocker($task, $tasks) === null
                    ? PublicationTaskStatus::PENDING : PublicationTaskStatus::WAITING;
                if ($task->status !== $next) {
                    $task->update(['status' => $next]);
                }
            }
        }, 3);
    }

    /** @param Collection<int, PublicationTask>|null $tasks Индекс по идентификатору задачи. */
    public function blocker(PublicationTask $task, ?Collection $tasks = null): ?string
    {
        if (! $task->dependent_task_id) {
            return null;
        }
        $tasks ??= $task->publication->tasks->keyBy('id');
        $seen = [$task->id => true];
        $id = $task->dependent_task_id;
        $waiting = null;
        while ($id !== null) {
            $parent = $tasks->get($id);
            if (! $parent || $parent->publication_id !== $task->publication_id || isset($seen[$id])) {
                return "Проверьте связь с задачей №{$id}";
            }
            $seen[$id] = true;
            if ($parent->status === PublicationTaskStatus::FAILED) {
                $error = (new PublicationTaskErrorPresenter)->present($parent->error);

                return "Задача №{$id} («{$parent->type->label()}») завершилась с ошибкой. {$error}";
            }
            if ($parent->status !== PublicationTaskStatus::SUCCESS) {
                $waiting = "Ожидает выполнения задачи №{$id}";
            }
            $id = $parent->dependent_task_id;
        }

        return $waiting;
    }
}
