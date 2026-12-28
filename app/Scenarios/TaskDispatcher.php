<?php

namespace App\Scenarios;

use App\Enums\PublicationTaskStatus;
use App\Enums\PublicationTaskType;
use App\Helpers\JobResolver;
use App\Helpers\PublicationTaskDependencyResolver;
use App\Models\PublicationTask;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class TaskDispatcher
{
    public function __construct(
        private JobResolver $jobResolver,
        private PublicationTaskDependencyResolver $dependencies = new PublicationTaskDependencyResolver,
    ) {}

    public function dispatch(int $publicationId): void
    {
        $this->dependencies->reconcile($publicationId);
        $pending = DB::table('publication_tasks')
            ->join('publications', 'publications.id', '=', 'publication_tasks.publication_id')
            ->where('publication_tasks.publication_id', $publicationId)
            ->where('publication_tasks.status', PublicationTaskStatus::PENDING->value);

        foreach ($pending->get(['publication_tasks.id', 'publication_tasks.type', 'publications.channel']) as $task) {
            try {
                DB::transaction(function () use ($task): void {
                    $claimed = PublicationTask::whereKey($task->id)->where('status', PublicationTaskStatus::PENDING)
                        ->lockForUpdate()->first();
                    if (! $claimed) {
                        return;
                    }

                    $claimed->update(['status' => PublicationTaskStatus::QUEUED]);
                    $job = $this->jobResolver->resolve(PublicationTaskType::from($task->type));
                    Bus::dispatch((new $job($task->id))->beforeCommit());
                });
            } catch (Throwable $e) {
                $type = PublicationTaskType::tryFrom($task->type);
                $label = $type?->label() ?? 'Публикация';
                Log::channel('job')->warning(strtoupper($task->channel).': '.$label.' — постановка в очередь отложена', ['task_id' => $task->id]);
                Log::channel($type?->logChannel() ?? 'posting')->error('Не удалось поставить задачу в очередь', [
                    'task_id' => $task->id,
                    'error_type' => $e::class,
                    'exception' => $e,
                ]);
            }
        }
    }
}
