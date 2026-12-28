<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\PublicationTaskStatus;
use App\Enums\PublicationTaskType;
use Illuminate\Support\Facades\DB;
use App\Exceptions\NotFoundException;
use App\Helpers\PublicationTaskDependencyResolver;
use App\Helpers\ScenarioVkPostTemplateResolver;
use App\Jobs\Concerns\DefersVkFloodControlledTask;
use App\Jobs\Concerns\MarksPublicationTaskFailedOnJobFailure;
use App\Models\Agent;
use App\Models\OfferImage;
use App\Services\Media\PostPhotoSelector;
use App\Models\PublicationTask;
use App\Models\VkUser;
use App\Models\VkWallPost;
use App\Scenarios\TaskDispatcher;
use App\Services\Posting\PostingTaskGate;
use App\Services\Vk\VkApiService;
use App\Services\Vk\VkCreationAttempt;
use App\Services\Vk\WallPost\VkPostContextFactory;
use App\Services\Vk\WallPost\VkPostGenerator;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use VK\Exceptions\VKApiException;

class CreateVkPostJob implements ShouldQueue
{
    use DefersVkFloodControlledTask;
    use Dispatchable;
    use InteractsWithQueue;
    use MarksPublicationTaskFailedOnJobFailure;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public function __construct(
        private readonly int $taskId,
        private readonly int $floodAttempt = 0,
    ) {}

    // После обновления старые фото могут иметь номер без подтверждённого владельца.
    private function restoreImageDependency(PublicationTask $post): bool
    {
        return DB::transaction(function () use ($post): bool {
            $updated = $post->parentTask()->where('publication_id', $post->publication_id)
                ->where('type', PublicationTaskType::VK_UPLOAD_IMAGES)
                ->where('status', PublicationTaskStatus::SUCCESS)
                ->update(['status' => PublicationTaskStatus::PENDING, 'error' => null]);
            if ($updated === 1) {
                $post->update(['status' => PublicationTaskStatus::WAITING, 'error' => null]);
            }

            return $updated === 1;
        });
    }

    public function handle(VkApiService $vkApi,
        ScenarioVkPostTemplateResolver $templateResolver,
        PublicationTaskDependencyResolver $taskDependencyResolver,
        TaskDispatcher $taskDispatcher): void
    {
        $task = PublicationTask::findOrFail($this->taskId);

        $attempt = new VkCreationAttempt($task);
        if (! $attempt->claim($this->floodAttempt)) {
            return;
        }

        if (! app(PostingTaskGate::class)->check($task)) {
            return;
        }

        try {
            $existingPost = VkWallPost::query()->where('task_id', $task->id)->first();
            if ($existingPost !== null) {
                $task->update(['status' => PublicationTaskStatus::SUCCESS, 'error' => null, 'external_id' => $existingPost->id]);
                $taskDependencyResolver->release($this->taskId);
                $taskDispatcher->dispatch($task->publication_id);

                return;
            }

            $task->load('publication.offer');
            $offer = $task->publication->offer;
            if (! $offer) {
                throw new NotFoundException('Оффер не найден');
            }

            /** @var Agent $agent */
            $agent = $offer->agent;
            /** @var VkUser|null $vkUser */
            $vkUser = $agent?->vkUser;

            if (! $agent || ! $vkUser) {
                throw new NotFoundException('Не найдены данные агента');
            }

            if ($vkUser->getToken() === '') {
                throw new NotFoundException('Для агента не задан токен');
            }

            $vkApi->setToken($vkUser->getToken());

            $context = (new VkPostContextFactory)->getContext($offer->id);
            $template = $templateResolver->resolve($task->publication->scenario);
            $message = (new VkPostGenerator)->generate($context, $template);

            $images = $offer->images()->orderBy('id')->get();
            $ownerId = (int) $vkUser->vk_user_id;
            $selected = app(PostPhotoSelector::class)->select($images, 10, $ownerId);
            if ($selected === [] && $images->isNotEmpty()) {
                if ($images->contains(fn (OfferImage $image): bool => $image->media_id > 0 && $image->vk_owner_id !== $ownerId)
                    && $this->restoreImageDependency($task)) {
                    $taskDispatcher->dispatch($task->publication_id);

                    return;
                }
                throw new NotFoundException('Нет загруженных фотографий для текущего аккаунта');
            }
            $attachments = array_map(fn (OfferImage $image) => "photo{$ownerId}_{$image->media_id}", $selected);

            $postId = $attempt->create('post', function () use ($vkApi, $vkUser, $message, $attachments): ?int {
                $result = $vkApi->wallPost((int) $vkUser->vk_user_id, $message, $attachments);
                $postId = $result['post_id'] ?? null;

                return is_numeric($postId) && (int) $postId > 0 ? (int) $postId : null;
            });

            $post = VkWallPost::create([
                'offer_id' => $offer->id,
                'post_id' => $postId,
                'owner_id' => (int) $vkUser->vk_user_id,
                'task_id' => (int) $this->taskId,
            ]);

            $task->update(['status' => PublicationTaskStatus::SUCCESS, 'error' => null, 'external_id' => $post->id]);

            Log::channel('job')->info('VK: Пост по офферу опубликован', [
                'offer' => $offer->code,
                'post_id' => $post->id,
            ]);

            $taskDependencyResolver->release($this->taskId);
            $taskDispatcher->dispatch($task->publication_id);
        } catch (NotFoundException $e) {
            $attempt->fail($e->getMessage());
            Log::channel('job')->warning('VK: Ошибка создания поста по офферу', ['task_id' => $this->taskId]);
            Log::channel($task->type->logChannel())->warning($e->getMessage(), ['exception' => $e, 'task_id' => $this->taskId]);
        } catch (VKApiException $e) {
            if ($this->deferOnFlood($task, $e)) {
                return;
            }

            $attempt->fail($e->getMessage());
            Log::channel($task->type->logChannel())->error($e->getMessage(), [
                'exception' => $e,
                'task_id' => $this->taskId,
                'error_code' => $e->getErrorCode(),
                'error_message' => $e->getErrorMessage() ?? '',
                'description' => $e->getDescription(),
                'vk_error' => $e->getError(),
            ]);
            Log::channel('job')->warning('VK: Ошибка создания поста по офферу', ['task_id' => $this->taskId]);
        } catch (\Throwable $e) {
            if ($this->deferOnFlood($task, $e)) {
                return;
            }

            $attempt->fail($e->getMessage());
            Log::channel($task->type->logChannel())->error($e->getMessage(), [
                'task_id' => $this->taskId,
                'exception' => $e,
            ]);
            Log::channel('job')->warning('VK: Ошибка создания поста по офферу', ['task_id' => $this->taskId]);
        }
    }
}
