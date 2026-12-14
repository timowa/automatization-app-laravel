<?php

namespace App\Scenarios;

use App\Enums\PublicationTaskStatus;
use App\Enums\PublicationTaskType;
use App\Helpers\JobResolver;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class TaskDispatcher
{
    public function __construct(private JobResolver $jobResolver) {}

    public function dispatch(int $publicationId): void
    {
        $pending = DB::table('publication_tasks')->where('publication_id', $publicationId)
            ->where('status', PublicationTaskStatus::PENDING->value);

        foreach ($pending->get(['id', 'type']) as $task) {
            try {
                DB::transaction(function () use ($pending, $task): void {
                    $claimed = (clone $pending)->where('id', $task->id)
                        ->update(['status' => PublicationTaskStatus::QUEUED->value]);
                    if ($claimed === 0) {
                        return;
                    }

                    $job = $this->jobResolver->resolve(PublicationTaskType::from($task->type));
                    Bus::dispatch((new $job($task->id))->beforeCommit());
                });
            } catch (Throwable $e) {
                Log::channel('job')->warning('Постановка задачи в очередь отложена', ['task_id' => $task->id]);
                Log::channel(PublicationTaskType::tryFrom($task->type)?->logChannel() ?? 'posting')->error('Не удалось поставить задачу в очередь', [
                    'task_id' => $task->id,
                    'error_type' => $e::class,
                ]);
            }
        }
    }
}
