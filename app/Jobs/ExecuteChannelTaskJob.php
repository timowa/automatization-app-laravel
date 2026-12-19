<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\PublicationTaskStatus;
use App\Enums\PublicationTaskType;
use App\Helpers\PublicationTaskDependencyResolver;
use App\Jobs\Concerns\MarksPublicationTaskFailedOnJobFailure;
use App\Models\PublicationTask;
use App\Scenarios\TaskDispatcher;
use App\Services\Ok\UnconfirmedOkPublication;
use App\Services\Ok\OkPublicationAccess;
use App\Services\Posting\ChannelRegistry;
use App\Services\Posting\PostingTaskGate;
use App\Services\Posting\Recovery\RecoveryMedia;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;
use Timowae\OkSdk\Exception\ApiException;
use Timowae\OkSdk\Exception\HttpException;
use Timowae\OkSdk\Exception\SdkException;
use Timowae\OkSdk\Exception\UnexpectedResponseException;

class ExecuteChannelTaskJob implements ShouldQueue
{
    use MarksPublicationTaskFailedOnJobFailure;
    use Queueable;

    public int $tries = 1;

    public function __construct(public readonly int $taskId) {}

    public function handle(ChannelRegistry $channels, PostingTaskGate $gate,
        PublicationTaskDependencyResolver $dependencies, TaskDispatcher $dispatcher): void
    {
        $task = PublicationTask::with('publication.offer.agent', 'parentTask')->findOrFail($this->taskId);
        if (! in_array($task->status, [PublicationTaskStatus::QUEUED, PublicationTaskStatus::PENDING], true)) {
            return;
        }
        if (! $gate->check($task)) {
            return;
        }
        $claimed = DB::transaction(function () use ($task): bool {
            $current = PublicationTask::whereKey($task->id)->whereIn('status', ['queued', 'pending'])
                ->lockForUpdate()->first();

            if (! $current) {
                return false;
            }
            $task->result = [...($current->result ?? []), 'attempt' => ($current->result['attempt'] ?? 0) + 1];

            return $current->update(['status' => PublicationTaskStatus::PROCESSING, 'result' => $task->result]);
        });
        if (! $claimed) {
            return;
        }
        $publication = $task->publication;
        $offer = $publication->offer;
        try {
            if (isset($task->result['recovery'])) {
                RecoveryMedia::verified($offer, $task);
            }
            $handler = $channels->handler($publication->channel);
            $reason = $channels->unavailableReason($publication->channel, $offer->agent);
            if ($reason !== null || ! $handler?->supports($task->operation)) {
                throw new RuntimeException($reason ?? 'Действие больше недоступно');
            }
            $result = $handler->send($offer, $task->operation, $task->destination,
                $task->parentTask ? [$task->parentTask->action_key => $task->parentTask->external_id] : [],
                $task->idempotency_key ?? "publication-task:{$task->id}", $publication->scenario->value);
            if ($result === '') {
                throw new RuntimeException('Missing external ID');
            }
            if ($task->type === PublicationTaskType::OK_MOMENT) {
                $task->result = [...$task->result, 'moment_published_at' => now()->toIso8601String()];
            }
            $task->update(['status' => PublicationTaskStatus::SUCCESS, 'external_id' => $result, 'error' => null]);
        } catch (Throwable $e) {
            $reason = $e instanceof UnconfirmedOkPublication
                ? 'Одноклассники не подтвердили отправку. Проверьте личную страницу агента.'
                : 'Не удалось отправить публикацию';
            if ($publication->channel === 'ok' && $e instanceof ApiException) {
                $reason = (new OkPublicationAccess)->record($task, $e) ?? $reason;
            }
            if ($e instanceof UnconfirmedOkPublication) {
                $task->result = [...($task->result ?? []), 'unconfirmed' => true];
            }
            $task->update(['status' => PublicationTaskStatus::FAILED, 'error' => $reason]);
            Log::channel('job')->warning('Ошибка отправки публикации', ['task_id' => $task->id]);
            $error = $e instanceof UnconfirmedOkPublication && $e->getPrevious() instanceof SdkException ? $e->getPrevious() : $e;
            $context = [
                'task_id' => $task->id, 'publication_id' => $publication->id,
                'offer_id' => $offer->id, 'agent_id' => $offer->agent_id,
                'channel' => $publication->channel, 'scenario' => $publication->scenario->value,
                'action_id' => $task->action_key, 'action_operation' => $task->operation,
                'destination' => $task->destination, 'error_type' => $e::class,
                'exception' => $publication->channel === 'ok' ? $error : null,
            ];
            if ($error instanceof SdkException) {
                $context['operation'] = $error->operation;
            }
            if ($error instanceof ApiException || $error instanceof HttpException || $error instanceof UnexpectedResponseException) {
                $context['http_status'] = $error->httpStatus;
            }
            if ($error instanceof ApiException) {
                $context += ['ok_error_code' => $error->okCode, 'ok_error_message' => $error->apiMessage, 'ok_error_field' => $error->errorField];
            }
            Log::channel($task->type->logChannel())->error('Ошибка отправки публикации', $context);

            return;
        }
        Log::channel('job')->info('Задача публикации выполнена', ['task_id' => $task->id, 'external_id' => $result]);
        $dependencies->release($task->id);
        $dispatcher->dispatch($publication->id);
    }
}
