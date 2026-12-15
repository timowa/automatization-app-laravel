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
use App\Models\VkWallPost;
use App\Scenarios\TaskDispatcher;
use App\Services\Posting\PostingTaskGate;
use App\Services\Vk\VkApiService;
use App\Services\Vk\WallPost\VkPostContextFactory;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use VK\Exceptions\VKApiException;

class EditVkProductJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use MarksPublicationTaskFailedOnJobFailure;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public function __construct(
        private readonly int $taskId,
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

            $offer = $this->resolveOffer($task);

            $agent = $offer->agent;
            $vkUser = $agent?->vkUser;

            if (! $vkUser || $vkUser->getToken() === '') {
                throw new NotFoundException('Для агента не задан токен');
            }

            $vkApi->setToken($vkUser->getToken());

            $context = (new VkPostContextFactory)->getContext($offer->id);

            $name = "{$context->getCategory()}, {$context->address}";
            $description = "Подробности по телефону: {$context->getAgentPhone()}\nАгент: {$context->agentName}";
            $price = $context->price;
            $categoryId = (int) config('vk.market_category_id', 1);

            $offerIds = Offer::query()
                ->where('code', $offer->code)
                ->pluck('id');

            $products = VkProduct::query()
                ->whereIn('offer_id', $offerIds)
                ->where('is_archived', false)
                ->get();

            if ($products->isEmpty()) {
                $task->update(['status' => PublicationTaskStatus::SUCCESS]);
                Log::channel('job')->info('Товары по офферу не редактировались: товаров нет', [
                    'offer' => $offer->code,
                ]);
                $taskDependencyResolver->release($this->taskId);
                $taskDispatcher->dispatch($task->publication_id);

                return;
            }

            $batchProducts = $products->map(fn ($product) => [
                'group_id' => (int) $product->group_id,
                'product_id' => (int) $product->product_id,
            ])->all();

            $chunks = array_chunk($batchProducts, 25);

            foreach ($chunks as $index => $chunk) {
                try {
                    $vkApi->editProductsBatch(
                        $chunk,
                        $name,
                        $description,
                        $price,
                        $categoryId
                    );
                } catch (\Throwable $th) {
                    Log::channel($task->type->logChannel())->error('Ошибка редактирования товаров в чанке', [
                        'chunk_index' => $index,
                        'offer_id' => $offer->id,
                        'error' => $th->getMessage(),
                    ]);
                }

                if ($index < count($chunks) - 1) {
                    usleep(350_000);
                }
            }

            $task->update(['status' => PublicationTaskStatus::SUCCESS]);

            Log::channel('job')->info('Товары по офферу отредактированы', [
                'offer' => $offer->code,
            ]);

            $taskDependencyResolver->release($this->taskId);
            $taskDispatcher->dispatch($task->publication_id);
        } catch (NotFoundException $e) {
            $task->update(['status' => PublicationTaskStatus::FAILED, 'error' => $e->getMessage()]);
            Log::channel('job')->warning('Ошибка редактирования товаров по офферу', ['task_id' => $this->taskId]);
        } catch (VKApiException $e) {
            $task->update(['status' => PublicationTaskStatus::FAILED, 'error' => $e->getMessage()]);
            Log::channel($task->type->logChannel())->error($e->getMessage(), [
                'task_id' => $this->taskId,
                'error_code' => $e->getErrorCode(),
                'error_message' => $e->getErrorMessage() ?? '',
                'description' => $e->getDescription(),
                'vk_error' => $e->getError(),
            ]);
            Log::channel('job')->warning('Ошибка редактирования товаров по офферу', ['task_id' => $this->taskId]);
        } catch (\Throwable $e) {
            $task->update(['status' => PublicationTaskStatus::FAILED, 'error' => $e->getMessage()]);
            Log::channel($task->type->logChannel())->error($e->getMessage(), [
                'task_id' => $this->taskId,
                'trace' => $e->getTraceAsString(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);
            Log::channel('job')->warning('Ошибка редактирования товаров по офферу', ['task_id' => $this->taskId]);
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
