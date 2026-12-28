<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\PostingChannel;
use App\Enums\PublicationTaskStatus;
use App\Exceptions\NotFoundException;
use App\Helpers\PublicationTaskDependencyResolver;
use App\Helpers\VkApiErrorInspector;
use App\Jobs\Concerns\DefersVkFloodControlledTask;
use App\Jobs\Concerns\MarksPublicationTaskFailedOnJobFailure;
use App\Models\PublicationTask;
use App\Models\VkProduct;
use App\Models\VkUser;
use App\Models\VkWallPost;
use App\Scenarios\TaskDispatcher;
use App\Services\Posting\ChannelGroupDirectory;
use App\Services\Posting\PostingTaskGate;
use App\Services\Posting\Recovery\RecoveryMedia;
use App\Services\Vk\VkApiService;
use App\Services\Vk\VkCreationAttempt;
use App\Services\Vk\WallPost\VkPostContextFactory;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use VK\Exceptions\VKApiException;

class CreateVkProductJob implements ShouldQueue
{
    use DefersVkFloodControlledTask;
    use Dispatchable;
    use InteractsWithQueue;
    use MarksPublicationTaskFailedOnJobFailure;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public int $timeout = 180;

    public function __construct(
        private readonly int $taskId,
        private readonly int $floodAttempt = 0,
    ) {}

    public function handle(VkApiService $vkApi,
        PublicationTaskDependencyResolver $taskDependencyResolver,
        TaskDispatcher $taskDispatcher): void
    {
        $task = PublicationTask::findOrFail($this->taskId);

        $attempt = new VkCreationAttempt($task);
        if (! $attempt->claim($this->floodAttempt)) {
            return;
        }

        if (! app(PostingTaskGate::class)->check($task, logFailure: true)) {
            return;
        }

        try {
            $parentTask = $task->parentTask;
            $postId = $parentTask?->external_id;
            $post = VkWallPost::find($postId);

            if (! $post) {
                throw new NotFoundException('Пост не найден');
            }

            $offer = $post->offer;
            if (! $offer) {
                throw new NotFoundException('Оффер не найден');
            }
            $agent = $offer->agent;
            /** @var VkUser|null $vkUser */
            $vkUser = $agent?->vkUser;

            if (! $vkUser || $vkUser->getToken() === '') {
                throw new NotFoundException('Для агента не задан токен');
            }

            $review = $task->result['recovery'] ?? null;
            $photos = $review ? RecoveryMedia::verified($offer, $task, $post) : null;
            $offerCity = $offer->city();
            if ($review && (! $offerCity || empty($review['groups']))) {
                throw new \DomainException('Не определены проверенные группы товара.');
            }
            if ($offerCity === null) {
                $task->update(['status' => PublicationTaskStatus::SKIPPED, 'error' => null]);
                Log::channel('job')->info('VK: Товары не созданы: у оффера не указан город', [
                    'offer' => $offer->code,
                ]);
                $taskDependencyResolver->release($this->taskId);
                $taskDispatcher->dispatch($task->publication_id);

                return;
            }

            $cityGroupIds = app(ChannelGroupDirectory::class)->idsFor(PostingChannel::VK, $offerCity);
            if ($review && array_diff(array_keys($review['groups']), $cityGroupIds)) {
                throw new \DomainException('Состав групп изменился после проверки.');
            }
            if ($cityGroupIds === []) {
                $task->update(['status' => PublicationTaskStatus::SKIPPED, 'error' => null]);
                Log::channel('job')->info('VK: Товары не созданы: нет групп для города', [
                    'offer' => $offer->code,
                    'city' => $offerCity->label(),
                ]);
                $taskDependencyResolver->release($this->taskId);
                $taskDispatcher->dispatch($task->publication_id);

                return;
            }

            $vkApi->setToken($vkUser->getToken());
            if ($review && ! $vkApi->wallPostExists($post->getFullId())) {
                throw new \DomainException('Исходный пост недоступен.');
            }

            $context = (new VkPostContextFactory)->getContext($offer->id);

            $name = "{$context->getCategory()}, {$context->address}";
            $description = "Подробности по телефону: {$context->getAgentPhone()}. Агент: {$context->agentName}";
            $price = $context->price;
            $categoryId = (int) config('vk.market_category_id', 1);

            $vkGroupIds = $vkApi->getGroupsWithMarketForUser((int) $vkUser->vk_user_id);
            $groupIds = array_values(array_intersect($cityGroupIds, $vkGroupIds));
            if ($review) {
                $selected = array_keys($review['groups']);
                if (array_diff($selected, $groupIds)) {
                    throw new \DomainException('Недостаточно прав для проверенного списка групп.');
                }
                $groupIds = $selected;
            }

            if (empty($groupIds)) {
                throw new NotFoundException('Нет доступных групп с товарами. Проверьте права агента ВКонтакте.');
            }

            $failedGroups = [];
            $failureMessages = [];

            foreach ($groupIds as $groupId) {
                $groupId = (int) $groupId;

                try {
                    if ($review && RecoveryMedia::productExists($offer, $task, $groupId)) {
                        continue;
                    }
                    $alreadyCreated = ! $review && VkProduct::query()
                        ->where('offer_id', $offer->id)
                        ->where('group_id', $groupId)
                        ->where(function ($query): void {
                            $query->where('is_archived', false)->orWhere('task_id', $this->taskId);
                        })
                        ->exists();
                    if ($alreadyCreated) {
                        continue;
                    }

                    $destination = 'product_'.$groupId;
                    $productId = $attempt->confirmed($destination);
                    if ($productId === null) {
                        $imageUrls = $photos ?? $offer->images->pluck('original_url')->toArray();
                        $photoIds = $vkApi->uploadMarketPhoto($groupId, $imageUrls);
                        if (! $this->hasMainPhoto($photoIds)) {
                            $failedGroups[] = $groupId;
                            $failureMessages[] = 'Нет главного фото товара';
                            Log::channel($task->type->logChannel())->warning('Товар не создан: нет главного фото', [
                                'group_id' => $groupId,
                                'offer_id' => $offer->id,
                            ]);

                            continue;
                        }

                        if ($review) {
                            RecoveryMedia::verified($offer->fresh(), $task, $post->fresh());
                            if (RecoveryMedia::productExists($offer, $task, $groupId)) {
                                continue;
                            }
                        }
                        $productId = $attempt->create($destination, fn (): ?int => $this->productIdFromResult(
                            $vkApi->createProductsBatch($groupId, $name, $description, $price, $categoryId, $photoIds)
                        ));
                    }

                    VkProduct::create([
                        'offer_id' => $offer->id,
                        'agent_id' => $agent->id,
                        'group_id' => $groupId,
                        'product_id' => $productId,
                        'task_id' => $this->taskId,
                    ]);
                } catch (\Throwable $th) {
                    if (($review && $th instanceof \DomainException) || VkApiErrorInspector::isFlood($th)) {
                        throw $th;
                    }

                    $failedGroups[] = $groupId;
                    $failureMessages[] = $th->getMessage();
                    Log::channel($task->type->logChannel())->error('Ошибка создания товаров в группе '.$groupId, [
                        'offer_id' => $offer->id,
                        'exception' => $th,
                        'task_id' => $this->taskId,
                        'group_id' => $groupId,
                    ]);
                }
            }

            if ($failedGroups !== []) {
                $task->update([
                    'status' => PublicationTaskStatus::FAILED,
                    'error' => $this->productFailureMessage($failureMessages),
                ]);
                Log::channel('job')->warning('VK: Ошибка создания товаров по офферу', [
                    'task_id' => $this->taskId,
                    'failed_groups' => $failedGroups,
                ]);

                return;
            }

            $task->update(['status' => PublicationTaskStatus::SUCCESS, 'error' => null]);

            Log::channel('job')->info('VK: Товары по офферу созданы', [
                'offer' => $offer->code,
            ]);

            $taskDependencyResolver->release($this->taskId);
            $taskDispatcher->dispatch($task->publication_id);
        } catch (NotFoundException $e) {
            $attempt->fail($e->getMessage());
            Log::channel($task->type->logChannel())->warning($e->getMessage(), [
                'exception' => $e,
                'task_id' => $this->taskId,
            ]);
            Log::channel('job')->warning('VK: Ошибка создания товаров по офферу', ['task_id' => $this->taskId]);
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
            Log::channel('job')->warning('VK: Ошибка создания товаров по офферу', ['task_id' => $this->taskId]);
        } catch (\Throwable $e) {
            if ($this->deferOnFlood($task, $e)) {
                return;
            }

            $attempt->fail($e->getMessage());
            Log::channel($task->type->logChannel())->error($e->getMessage(), [
                'task_id' => $this->taskId,
                'exception' => $e,
            ]);
            Log::channel('job')->warning('VK: Ошибка создания товаров по офферу', ['task_id' => $this->taskId]);
        }
    }

    /**
     * @param  list<mixed>  $photoIds
     */
    private function hasMainPhoto(array $photoIds): bool
    {
        $mainPhotoId = $photoIds[0] ?? null;

        return is_numeric($mainPhotoId) && (int) $mainPhotoId > 0;
    }

    private function productIdFromResult(mixed $results): ?int
    {
        if (is_numeric($results) && (int) $results > 0) {
            return (int) $results;
        }

        if (! is_array($results)) {
            return null;
        }

        if (isset($results['market_item_id']) && is_numeric($results['market_item_id']) && (int) $results['market_item_id'] > 0) {
            return (int) $results['market_item_id'];
        }

        foreach ($results as $result) {
            if (! is_array($result)) {
                continue;
            }

            $response = $result['response'] ?? null;
            if (is_array($response) && isset($response['market_item_id']) && is_numeric($response['market_item_id'])) {
                $productId = (int) $response['market_item_id'];

                return $productId > 0 ? $productId : null;
            }

            if (is_numeric($response) && (int) $response > 0) {
                return (int) $response;
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $failureMessages
     */
    private function productFailureMessage(array $failureMessages): string
    {
        $unique = array_values(array_unique(array_filter($failureMessages, static fn (string $message): bool => $message !== '')));
        if ($unique === []) {
            return 'Не удалось создать товар. Задачу можно повторить.';
        }

        $message = implode('; ', $unique);
        if (! str_contains($message, VkCreationAttempt::UNCERTAIN) && ! str_contains($message, 'повторить')) {
            $message .= ' Задачу можно повторить.';
        }

        return $message;
    }
}
