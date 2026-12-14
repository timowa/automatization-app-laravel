<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\City;
use App\Enums\PublicationTaskStatus;
use App\Exceptions\NotFoundException;
use App\Helpers\PublicationTaskDependencyResolver;
use App\Jobs\Concerns\MarksPublicationTaskFailedOnJobFailure;
use App\Models\PublicationTask;
use App\Models\VkUser;
use App\Models\VkWallPost;
use App\Scenarios\TaskDispatcher;
use App\Services\Posting\PostingTaskGate;
use App\Services\Vk\VkApiService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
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

        if ($task->status !== PublicationTaskStatus::QUEUED) {
            return;
        }

        if (! app(PostingTaskGate::class)->check($task)) {
            return;
        }

        try {
            $task->update(['status' => PublicationTaskStatus::PROCESSING]);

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
                $task->update(['status' => PublicationTaskStatus::SUCCESS]);
                Log::channel('job')->info('Репост не выполнен: у оффера не указан город', [
                    'offer' => $offer->code,
                ]);
                $taskDependencyResolver->release($this->taskId);
                $taskDispatcher->dispatch($task->publication_id);

                return;
            }

            $acceptingCityValues = array_map(
                fn (City $c) => $c->value,
                $offerCity->acceptedGroupCities()
            );

            $groupIds = DB::table('channel_groups')->where('channel', 'vk')
                ->whereIn('city', $acceptingCityValues)->distinct()->pluck('group_id')->all();
            if ($groupIds === []) {
                $task->update(['status' => PublicationTaskStatus::SUCCESS]);
                Log::channel('job')->info('Репост не выполнен: нет групп для города', [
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
            try {
                $result = $vkApi->createReposts((int) $vkUser->vk_user_id, $post->getFullId(), $groupIds);
            } catch (\Throwable $e) {
                if ($e->getMessage() !== VkApiService::NO_REPOST_RIGHTS_MESSAGE) {
                    throw $e;
                }

                $task->update(['status' => PublicationTaskStatus::SUCCESS]);
                Log::channel('job')->warning('Репост не выполнен: нет групп, в которые пользователь имеет право постить', [
                    'agent_id' => $agent->id,
                    'vk_user_id' => $vkUser->vk_user_id,
                    'group_ids' => array_values($groupIds),
                ]);
                $taskDependencyResolver->release($this->taskId);
                $taskDispatcher->dispatch($task->publication_id);

                return;
            }

            $successGroupIds = [];

            foreach ($result as $res) {
                $groupId = $res['group_id'] ?? null;
                $response = $res['response'] ?? null;

                if (is_array($response) && isset($response['success']) && $response['success'] === 1) {
                    $successGroupIds[] = $groupId;

                    continue;
                }

                Log::channel('vk-reposts')->warning('Репост не выполнен', [
                    'post_id' => $postId,
                    'group_id' => $groupId,
                    'response' => $response,
                ]);
            }

            $task->update(['status' => PublicationTaskStatus::SUCCESS]);

            Log::channel('job')->info('Репосты по офферу выполнены', [
                'offer' => $offer->code,
                'post_id' => $post->id,
                'group_ids' => $successGroupIds,
            ]);

            $taskDependencyResolver->release($this->taskId);
            $taskDispatcher->dispatch($task->publication_id);
        } catch (NotFoundException $e) {
            $task->update(['status' => PublicationTaskStatus::FAILED, 'error' => $e->getMessage()]);
            Log::channel('job')->warning('Ошибка репоста по офферу', ['task_id' => $this->taskId]);
        } catch (VKApiException $e) {
            $task->update(['status' => PublicationTaskStatus::FAILED, 'error' => $e->getMessage()]);
            Log::channel('vk-reposts')->error($e->getMessage(), [
                'task_id' => $this->taskId,
                'error_code' => $e->getErrorCode(),
                'error_message' => $e->getErrorMessage() ?? '',
                'description' => $e->getDescription(),
                'vk_error' => $e->getError(),
            ]);
            Log::channel('job')->warning('Ошибка репоста по офферу', ['task_id' => $this->taskId]);
        } catch (\Throwable $e) {
            $task->update(['status' => PublicationTaskStatus::FAILED, 'error' => $e->getMessage()]);
            Log::channel('vk-reposts')->error($e->getMessage(), [
                'task_id' => $this->taskId,
                'trace' => $e->getTraceAsString(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);
            Log::channel('job')->warning('Ошибка репоста по офферу', ['task_id' => $this->taskId]);
        }
    }
}
