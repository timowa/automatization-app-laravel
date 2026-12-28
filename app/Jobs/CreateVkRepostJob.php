<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\PostingChannel;
use App\Enums\PublicationTaskStatus;
use App\Exceptions\NotFoundException;
use App\Helpers\PublicationTaskDependencyResolver;
use App\Jobs\Concerns\MarksPublicationTaskFailedOnJobFailure;
use App\Models\PublicationTask;
use App\Models\VkUser;
use App\Models\VkWallPost;
use App\Scenarios\TaskDispatcher;
use App\Services\Posting\ChannelGroupDirectory;
use App\Services\Posting\PostingTaskGate;
use App\Services\Vk\VkApiService;
use App\Services\Vk\VkBatchDelivery;
use App\Services\Vk\VkCreationAttempt;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use VK\Exceptions\VKApiException;

class CreateVkRepostJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use MarksPublicationTaskFailedOnJobFailure;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public function __construct(
        private readonly int $taskId
    ) {}

    public function handle(VkApiService $vkApi,
        PublicationTaskDependencyResolver $taskDependencyResolver,
        TaskDispatcher $taskDispatcher): void
    {
        $task = PublicationTask::findOrFail($this->taskId);

        if (! (new VkCreationAttempt($task))->claim()) {
            return;
        }

        if (! app(PostingTaskGate::class)->check($task)) {
            return;
        }

        try {
            $parentTask = $task->parentTask;
            $postId = $parentTask->external_id;
            $post = VkWallPost::find($postId);
            if (! $post) {
                throw new NotFoundException('Пост не найден');
            }

            $offer = $post->offer;
            if (! $offer) {
                throw new NotFoundException('Оффер для поста не найден');
            }

            $offerCity = $offer->city();
            if ($offerCity === null) {
                $task->update(['status' => PublicationTaskStatus::SKIPPED, 'error' => null]);
                Log::channel('job')->info('VK: Репост не выполнен: у оффера не указан город', [
                    'offer' => $offer->code,
                ]);
                $taskDependencyResolver->release($this->taskId);
                $taskDispatcher->dispatch($task->publication_id);

                return;
            }

            $groupIds = app(ChannelGroupDirectory::class)->idsFor(PostingChannel::VK, $offerCity);
            if ($groupIds === []) {
                $task->update(['status' => PublicationTaskStatus::SKIPPED, 'error' => null]);
                Log::channel('job')->info('VK: Репост не выполнен: нет групп для города', [
                    'offer' => $offer->code,
                    'city' => $offerCity->label(),
                ]);
                $taskDependencyResolver->release($this->taskId);
                $taskDispatcher->dispatch($task->publication_id);

                return;
            }

            $agent = $offer->agent;
            if ($agent === null) {
                throw new NotFoundException('Для агента не задан токен');
            }

            /** @var VkUser|null $vkUser */
            $vkUser = $agent->vkUser;
            if (! $vkUser || $vkUser->getToken() === '') {
                throw new NotFoundException('Для агента не задан токен');
            }

            $vkApi->setToken($vkUser->getToken());
            $groupIds = $vkApi->repostTargetGroups((int) $vkUser->vk_user_id, $groupIds);
            if ($groupIds === [] && array_filter($task->result['vk_reposts'] ?? []) === []) {
                throw new \RuntimeException('Нет групп ВКонтакте, в которых агент может сделать репост.');
            }

            (new VkBatchDelivery($task))->reposts($groupIds, fn (array $chunk): array =>
                $vkApi->createReposts($post->getFullId(), $chunk));

            $task->update(['status' => PublicationTaskStatus::SUCCESS, 'error' => null]);

            Log::channel('job')->info('VK: Репосты по офферу выполнены', [
                'offer' => $offer->code,
                'post_id' => $post->id,
                'group_ids' => $groupIds,
            ]);

            $taskDependencyResolver->release($this->taskId);
            $taskDispatcher->dispatch($task->publication_id);
        } catch (NotFoundException $e) {
            $task->update(['status' => PublicationTaskStatus::FAILED, 'error' => $e->getMessage()]);
            Log::channel('job')->warning('VK: Ошибка репоста по офферу', ['task_id' => $this->taskId]);
            Log::channel($task->type->logChannel())->error($e->getMessage(), ['exception' => $e, 'task_id' => $this->taskId]);
        } catch (VKApiException $e) {
            $task->update(['status' => PublicationTaskStatus::FAILED, 'error' => $e->getMessage()]);
            Log::channel($task->type->logChannel())->error($e->getMessage(), [
                'exception' => $e,
                'task_id' => $this->taskId,
                'error_code' => $e->getErrorCode(),
                'error_message' => $e->getErrorMessage() ?? '',
                'description' => $e->getDescription(),
                'vk_error' => $e->getError(),
            ]);
            Log::channel('job')->warning('VK: Ошибка репоста по офферу', ['task_id' => $this->taskId]);
        } catch (\Throwable $e) {
            $task->update(['status' => PublicationTaskStatus::FAILED, 'error' => $e->getMessage()]);
            Log::channel($task->type->logChannel())->error($e->getMessage(), [
                'task_id' => $this->taskId,
                'exception' => $e,
            ]);
            Log::channel('job')->warning('VK: Ошибка репоста по офферу', ['task_id' => $this->taskId]);
        }
    }
}
