<?php

declare(strict_types=1);

namespace App\Jobs\Concerns;

use App\Enums\PublicationTaskStatus;
use App\Helpers\VkApiErrorInspector;
use App\Models\PublicationTask;
use App\Services\Vk\VkCreationAttempt;
use Illuminate\Support\Facades\Log;
use Throwable;

trait DefersVkFloodControlledTask
{
    protected function deferOnFlood(PublicationTask $task, Throwable $e): bool
    {
        if ($task->status !== PublicationTaskStatus::PROCESSING || ! VkApiErrorInspector::isFlood($e)) {
            return false;
        }

        if ($this->floodAttempt + 1 >= VkApiErrorInspector::FLOOD_MAX_ATTEMPTS) {
            return false;
        }

        Log::channel($task->type->logChannel())->warning('ВКонтакте ограничил частоту запросов', [
            'task_id' => $task->id,
            'attempt' => $this->floodAttempt + 1,
            'exception' => $e,
        ]);
        Log::channel('job')->warning('VK: '.$task->type->label().' — выполнение отложено', [
            'task_id' => $task->id,
            'attempt' => $this->floodAttempt + 1,
        ]);

        $this->scheduleRetry($task, $this->floodAttempt + 1, VkApiErrorInspector::FLOOD_RETRY_DELAY_SECONDS);

        return true;
    }

    protected function scheduleRetry(PublicationTask $task, int $attempt, int $delay): void
    {
        (new VkCreationAttempt($task))->markRetry($attempt);
        self::dispatch($this->taskId, $attempt)->delay(now()->addSeconds($delay));
    }
}
