<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\PublicationTaskStatus;
use App\Exceptions\NotFoundException;
use App\Helpers\PublicationTaskDependencyResolver;
use App\Jobs\Concerns\DefersVkFloodControlledTask;
use App\Jobs\Concerns\MarksPublicationTaskFailedOnJobFailure;
use App\Models\Agent;
use App\Models\OfferImage;
use App\Models\PublicationTask;
use App\Models\VkUser;
use App\Scenarios\TaskDispatcher;
use App\Services\Posting\PostingTaskGate;
use App\Services\Vk\VkApiService;
use App\Services\Vk\VkImageSaveUncertain;
use App\Services\Vk\WallPost\VkPostContextFactory;
use App\Services\Vk\VkCreationAttempt;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use VK\Exceptions\VKApiException;

class UploadVkImagesJob implements ShouldQueue
{
    use DefersVkFloodControlledTask;
    use Dispatchable;
    use InteractsWithQueue;
    use MarksPublicationTaskFailedOnJobFailure;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public int $timeout = 600;

    private const RETRY_DELAYS = [10, 60];

    private const BATCH_SIZE = 3;

    public function __construct(
        private readonly int $taskId,
        private readonly int $floodAttempt = 0,
        private readonly ?int $sequence = null,
        private array $batchIds = [],
    ) {}

    // У каждой партии свой бюджет повторов. Номер доставки растёт на протяжении всей задачи.
    protected function scheduleRetry(PublicationTask $task, int $attempt, int $delay): void
    {
        $next = ($this->sequence ?? $this->floodAttempt) + 1;
        (new VkCreationAttempt($task))->markRetry($next);
        self::dispatch($this->taskId, $attempt, $next, $attempt > 0 ? $this->batchIds : [])
            ->delay(now()->addSeconds($delay));
    }

    public function handle(
        VkApiService $vkApi,
        PublicationTaskDependencyResolver $taskDependencyResolver,
        TaskDispatcher $taskDispatcher,
    ): void {
        $task = PublicationTask::findOrFail($this->taskId);

        $attempt = new VkCreationAttempt($task);
        if (! $attempt->claim($this->sequence ?? $this->floodAttempt)) {
            return;
        }

        if (! app(PostingTaskGate::class)->check($task)) {
            return;
        }

        try {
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
            $imageCaption = $context->getImageCaption();

            $ownerId = (int) $vkUser->vk_user_id;
            $images = OfferImage::where('offer_id', $offer->id);
            if ($this->sequence === null && $this->floodAttempt === 0) {
                (clone $images)->where('vk_failed_task_id', $task->id)->update(['vk_failed_task_id' => null]);
            }
            (clone $images)->whereNotNull('media_id')
                ->where(fn ($query) => $query->whereNull('vk_owner_id')->orWhere('vk_owner_id', '!=', $ownerId))
                ->update(['media_id' => null, 'vk_owner_id' => null]);

            $pending = (clone $images)->whereNull('media_id')->whereNull('vk_failed_task_id')->where('vk_save_pending', false);
            $pendingImages = (clone $pending)
                ->when($this->batchIds ?? [], fn ($query, $ids) => $query->whereIn('id', $ids))
                ->orderBy('sort_order')
                ->orderBy('id')
                ->limit(self::BATCH_SIZE)
                ->get();

            $this->batchIds = $pendingImages->modelKeys();

            $failedImages = 0;
            foreach ($pendingImages as $image) {
                try {
                    $mediaId = $vkApi->withImageContext([
                        'task_id' => $this->taskId,
                        'offer_code' => $offer->code,
                        'image_id' => $image->id,
                        'before_save' => fn () => $image->update(['vk_save_pending' => true]),
                        'save_rejected' => fn () => $image->update(['vk_save_pending' => false]),
                    ], fn () => $vkApi->uploadWallPhoto(
                        $image->original_url,
                        (int) $vkUser->vk_user_id,
                        $imageCaption,
                        strict: true,
                    ));
                } catch (VkImageSaveUncertain) {
                    continue;
                }

                if ($mediaId === null || $mediaId <= 0) {
                    $failedImages++;

                    continue;
                }

                $image->update(['media_id' => $mediaId, 'vk_owner_id' => $ownerId, 'vk_save_pending' => false]);
                Log::channel('job')->info('VK: Изображение загружено', [
                    'offer' => $offer->code,
                    'image_id' => $image->id,
                    'media_id' => $mediaId,
                ]);
            }

            if ($failedImages > 0 && isset(self::RETRY_DELAYS[$this->floodAttempt])) {
                $this->scheduleRetry($task, $this->floodAttempt + 1, self::RETRY_DELAYS[$this->floodAttempt] + random_int(0, 3));
                Log::channel('job')->warning('VK: Загрузка недостающих фотографий отложена', [
                    'task_id' => $task->id,
                    'failed_count' => $failedImages,
                ]);

                return;
            }

            if ($failedImages > 0) {
                (clone $pending)->whereIn('id', $this->batchIds)->update(['vk_failed_task_id' => $task->id]);
                Log::channel($task->type->logChannel())->warning('Часть фотографий недоступна', [
                    'task_id' => $task->id,
                    'failed_count' => $failedImages,
                ]);
            }

            if ($pending->exists()) {
                $this->scheduleRetry($task, 0, 0);

                return;
            }

            $missing = (clone $images)->whereNull('media_id');
            $uncertain = (clone $missing)->where('vk_save_pending', true)->count();
            if ($uncertain > 0) {
                $attempt->fail("Не удалось подтвердить загрузку {$missing->count()} изображений. Неопределённый результат сохранения: {$uncertain}. Нужна проверка во ВКонтакте.");

                return;
            }

            if ((clone $images)->exists() && ! (clone $images)->where('media_id', '>', 0)->exists()) {
                $attempt->fail('Не удалось загрузить ни одной фотографии');

                return;
            }

            $task->update(['status' => PublicationTaskStatus::SUCCESS, 'error' => null]);
            Log::channel('job')->info('VK: Изображения оффера загружены', [
                'offer' => $offer->code,
                'count' => $pendingImages->count(),
            ]);

            $taskDependencyResolver->release($this->taskId);
            $taskDispatcher->dispatch($task->publication_id);
        } catch (\Throwable $error) {
            if ($this->deferOnFlood($task, $error)) {
                return;
            }

            $message = $error instanceof NotFoundException ? $error->getMessage() : 'ВКонтакте не принял фотографии';
            $attempt->fail($message);
            Log::channel($task->type->logChannel())->error($message, [
                'task_id' => $this->taskId,
                'error_type' => $error::class,
                'error_code' => $error instanceof VKApiException ? $error->getErrorCode() : null,
            ]);
            Log::channel('job')->warning('VK: Ошибка загрузки изображений оффера', ['task_id' => $this->taskId]);
        }
    }
}
