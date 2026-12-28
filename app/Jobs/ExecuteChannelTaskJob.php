<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\PublicationTaskStatus;
use App\Enums\PublicationTaskType;
use App\Helpers\PublicationTaskDependencyResolver;
use App\Jobs\Concerns\MarksPublicationTaskFailedOnJobFailure;
use App\Models\PublicationTask;
use App\Scenarios\TaskDispatcher;
use App\Services\Ok\OkPublicationAccess;
use App\Services\Ok\UnconfirmedOkPublication;
use App\Services\Posting\ChannelRegistry;
use App\Services\Posting\PostingTaskGate;
use App\Services\Posting\Recovery\RecoveryMedia;
use App\Services\PublicationTaskErrorPresenter;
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
        $channel = strtoupper($publication->channel);
        $unavailable = null;
        try {
            if (isset($task->result['recovery'])) {
                RecoveryMedia::verified($offer, $task);
            }
            $handler = $channels->handler($publication->channel);
            $reason = $channels->unavailableReason($publication->channel, $offer->agent);
            if ($reason !== null || ! $handler?->supports($task->operation)) {
                $unavailable = $reason ?? 'Это действие больше недоступно для выбранной площадки.';
                throw new RuntimeException($unavailable);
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
            $reason = $unavailable ?? $this->failureMessage($task, $e);
            if ($e instanceof UnconfirmedOkPublication) {
                $task->result = [...($task->result ?? []), 'unconfirmed' => true];
            }
            $task->update(['status' => PublicationTaskStatus::FAILED, 'error' => $reason]);
            $message = match ($task->operation) {
                'post' => 'Ошибка публикации поста',
                'reshare' => 'Ошибка репоста',
                'moment' => 'Ошибка публикации Момента',
                'product' => 'Ошибка создания или обновления товара',
                'close' => 'Ошибка закрытия товара',
                default => $task->type->label().' — ошибка',
            };
            Log::channel('job')->warning($channel.': '.$message, ['task_id' => $task->id]);
            $error = $e instanceof UnconfirmedOkPublication && $e->getPrevious() instanceof SdkException ? $e->getPrevious() : $e;
            $context = [
                'task_id' => $task->id, 'publication_id' => $publication->id,
                'offer_id' => $offer->id, 'agent_id' => $offer->agent_id,
                'channel' => $publication->channel, 'scenario' => $publication->scenario->value,
                'action_id' => $task->action_key, 'action_operation' => $task->operation,
                'destination' => $task->destination, 'error_type' => $e::class,
                'exception' => $error,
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
            $dispatcher->dispatch($publication->id);

            return;
        }
        $message = match ($task->operation) {
            'post' => 'Пост опубликован',
            'reshare' => 'Репост выполнен',
            'moment' => 'Момент опубликован',
            'product' => 'Товар создан или обновлён',
            'close' => 'Товар закрыт',
            default => $task->type->label().' — выполнено',
        };
        Log::channel('job')->info($channel.': '.$message, ['task_id' => $task->id, 'external_id' => $result]);
        $dependencies->release($task->id);
        $dispatcher->dispatch($publication->id);
    }

    private function failureMessage(PublicationTask $task, Throwable $error): string
    {
        if ($error instanceof UnconfirmedOkPublication) {
            return $task->destination === 'profile'
                ? 'Одноклассники не подтвердили отправку. Проверьте личную страницу агента.'
                : 'Одноклассники не подтвердили отправку. Проверьте группу, в которую отправлялась публикация.';
        }

        if ($task->publication->channel === 'ok' && $error instanceof ApiException) {
            if ($task->type === PublicationTaskType::OK_REPOST
                && str_contains($error->apiMessage ?? '', PublicationTaskErrorPresenter::OK_GROUP_RESHARE_ERROR)) {
                return PublicationTaskErrorPresenter::OK_GROUP_RESHARE_DENIED;
            }

            if ($task->type === PublicationTaskType::OK_PRODUCT
                && str_contains($error->apiMessage ?? '', PublicationTaskErrorPresenter::OK_GROUP_PRODUCT_ERROR)) {
                return PublicationTaskErrorPresenter::OK_GROUP_PRODUCT_DENIED;
            }

            return (new OkPublicationAccess)->record($task, $error)
                ?? match (true) {
                    $error->okCode === 8 => PublicationTaskErrorPresenter::OK_RATE_LIMIT,
                    default => 'Одноклассники отклонили действие. Если ошибка повторится, обратитесь к администратору.',
                };
        }

        return match (true) {
            $task->publication->channel === 'ok' && $error instanceof HttpException => 'Не удалось связаться с Одноклассниками. Повторите попытку позже.',
            $task->publication->channel === 'ok' && $error instanceof UnexpectedResponseException => 'Одноклассники вернули ответ, по которому нельзя определить результат. Проверьте публикацию.',
            default => 'Не удалось отправить публикацию',
        };
    }
}
