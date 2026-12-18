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

    public int $timeout = 180;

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

            $pendingImages = OfferImage::where('offer_id', $offer->id)
                ->when($this->batchIds ?? [], fn ($query, $ids) => $query->whereIn('id', $ids))
                ->whereNull('media_id')
                ->orderBy('sort_order')
                ->orderBy('id')
                ->limit(self::BATCH_SIZE)
                ->get();

            $this->batchIds = $pendingImages->modelKeys();
            if ($pendingImages->isEmpty() && ! OfferImage::where('offer_id', $offer->id)->whereNull('media_id')->exists()) {
                $task->update(['status' => PublicationTaskStatus::SUCCESS]);
                Log::channel('job')->info('Изображения оффера уже загружены', [
                    'offer' => $offer->code,
                ]);
                $taskDependencyResolver->release($this->taskId);
                $taskDispatcher->dispatch($task->publication_id);

                return;
            }

            $failedImages = 0;
            foreach ($pendingImages as $image) {
                $mediaId = $vkApi->uploadWallPhoto(
                    $image->original_url,
                    (int) $vkUser->vk_user_id,
                    $imageCaption,
                );

                if ($mediaId === null || $mediaId <= 0) {
                    $failedImages++;
                    continue;
                }

                $image->update(['media_id' => $mediaId]);
                Log::channel('job')->info('Изображение загружено', [
                    'offer' => $offer->code,
                    'image_id' => $image->id,
                    'media_id' => $mediaId,
                ]);
            }

            if ($failedImages > 0 && isset(self::RETRY_DELAYS[$this->floodAttempt])) {
                $this->scheduleRetry($task, $this->floodAttempt + 1, self::RETRY_DELAYS[$this->floodAttempt] + random_int(0, 3));
                Log::channel('job')->warning('Загрузка недостающих фотографий отложена', [
                    'task_id' => $task->id,
                    'failed_count' => $failedImages,
                ]);

                return;
            }

            if ($failedImages > 0) {
                $task->update([
                    'status' => PublicationTaskStatus::FAILED,
                    'error' => "Не удалось загрузить {$failedImages} изображений из {$pendingImages->count()}",
                ]);
                Log::channel('job')->warning('Ошибка загрузки изображений оффера', [
                    'task_id' => $this->taskId,
                    'failed_count' => $failedImages,
                ]);

                return;
            }

            if (OfferImage::where('offer_id', $offer->id)->whereNull('media_id')->exists()) {
                $this->scheduleRetry($task, 0, 0);

                return;
            }

            $task->update(['status' => PublicationTaskStatus::SUCCESS, 'error' => null]);
            Log::channel('job')->info('Изображения оффера загружены', [
                'offer' => $offer->code,
                'count' => $pendingImages->count(),
            ]);

            $taskDependencyResolver->release($this->taskId);
            $taskDispatcher->dispatch($task->publication_id);
        } catch (NotFoundException $e) {
            $attempt->fail($e->getMessage());
            Log::channel('job')->warning('Ошибка загрузки изображений оффера', ['task_id' => $this->taskId]);
            Log::channel($task->type->logChannel())->warning($e->getMessage(), ['task_id' => $this->taskId]);
        } catch (VKApiException $e) {
            if ($this->deferOnFlood($task, $e)) {
                return;
            }

            $attempt->fail($e->getMessage());
            Log::channel($task->type->logChannel())->error($e->getMessage(), [
                'task_id' => $this->taskId,
                'error_code' => $e->getErrorCode(),
                'error_message' => $e->getErrorMessage() ?? '',
                'description' => $e->getDescription(),
                'vk_error' => $e->getError(),
            ]);
            Log::channel('job')->warning('Ошибка загрузки изображений оффера', ['task_id' => $this->taskId]);
        } catch (\Throwable $e) {
            if ($this->deferOnFlood($task, $e)) {
                return;
            }

            $attempt->fail($e->getMessage());
            Log::channel($task->type->logChannel())->error($e->getMessage(), [
                'task_id' => $this->taskId,
                'trace' => $e->getTraceAsString(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);
            Log::channel('job')->warning('Ошибка загрузки изображений оффера', ['task_id' => $this->taskId]);
        }
    }
}
