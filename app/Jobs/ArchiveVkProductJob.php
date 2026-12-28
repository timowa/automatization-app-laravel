<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\PublicationTaskStatus;
use App\Exceptions\NotFoundException;
use App\Helpers\PublicationTaskDependencyResolver;
use App\Jobs\Concerns\MarksPublicationTaskFailedOnJobFailure;
use App\Models\Offer;
use App\Models\PublicationTask;
use App\Models\VkProduct;
use App\Models\VkUser;
use App\Models\VkWallPost;
use App\Scenarios\TaskDispatcher;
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

class ArchiveVkProductJob implements ShouldQueue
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
            $offer = $this->resolveOffer($task);

            $offerIds = Offer::query()
                ->where('code', $offer->code)
                ->where('id', '<=', $offer->id)
                ->pluck('id');

            $products = VkProduct::query()
                ->whereIn('offer_id', $offerIds)
                ->where('is_archived', false)
                ->get();

            if ($products->isEmpty()) {
                $task->update(['status' => PublicationTaskStatus::SKIPPED, 'error' => null]);

                Log::channel('job')->info('VK: Архивация товаров не требуется', [
                    'offer' => $offer->code,
                ]);

                $taskDependencyResolver->release($this->taskId);
                $taskDispatcher->dispatch($task->publication_id);

                return;
            }

            $agent = $offer->agent;
            /** @var VkUser|null $vkUser */
            $vkUser = $agent?->vkUser;

            if (! $vkUser || $vkUser->getToken() === '') {
                throw new NotFoundException('Для агента не задан токен');
            }

            $vkApi->setToken($vkUser->getToken());

            (new VkBatchDelivery($task))->products(
                $products,
                $vkApi->archiveProductsBatch(...),
                archive: true,
            );

            $task->update(['status' => PublicationTaskStatus::SUCCESS, 'error' => null]);

            Log::channel('job')->info('VK: Товары по офферу архивированы', [
                'offer' => $offer->code,
            ]);

            $taskDependencyResolver->release($this->taskId);
            $taskDispatcher->dispatch($task->publication_id);
        } catch (NotFoundException $e) {
            $task->update(['status' => PublicationTaskStatus::FAILED, 'error' => $e->getMessage()]);
            Log::channel('job')->warning('VK: Ошибка архивации товаров по офферу', ['task_id' => $this->taskId]);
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
            Log::channel('job')->warning('VK: Ошибка архивации товаров по офферу', ['task_id' => $this->taskId]);
        } catch (\Throwable $e) {
            $task->update(['status' => PublicationTaskStatus::FAILED, 'error' => $e->getMessage()]);
            Log::channel($task->type->logChannel())->error($e->getMessage(), [
                'task_id' => $this->taskId,
                'exception' => $e,
            ]);
            Log::channel('job')->warning('VK: Ошибка архивации товаров по офферу', ['task_id' => $this->taskId]);
        }
    }

    private function resolveOffer(PublicationTask $task): Offer
    {
        $parentTask = $task->parentTask;
        if ($parentTask !== null) {
            $post = VkWallPost::find($parentTask->external_id);
            if (! $post) {
                throw new NotFoundException('Пост не найден');
            }

            if (! $post->offer) {
                throw new NotFoundException('Оффер не найден');
            }

            return $post->offer;
        }

        $offer = $task->publication?->offer;
        if (! $offer) {
            throw new NotFoundException('Оффер не найден');
        }

        return $offer;
    }
}
