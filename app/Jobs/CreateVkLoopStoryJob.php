<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\Deal;
use App\Enums\PublicationTaskStatus;
use App\Exceptions\NotFoundException;
use App\Exceptions\StoryPublicationSkippedException;
use App\Exceptions\VkStoryNotSavedException;
use App\Helpers\PublicationTaskDependencyResolver;
use App\Interfaces\VkStoriesTemplateInterface;
use App\Jobs\Concerns\MarksPublicationTaskFailedOnJobFailure;
use App\Models\PublicationTask;
use App\Models\VkLoopStory;
use App\Models\VkUser;
use App\Models\VkWallPost;
use App\Scenarios\TaskDispatcher;
use App\Services\OfferSnapshots;
use App\Services\Posting\PostingTaskGate;
use App\Services\Vk\Stories\Templates\RentStoriesTemplate;
use App\Services\Vk\Stories\Templates\SaleStoriesTemplate;
use App\Services\Vk\Stories\VkStoriesContext;
use App\Services\Vk\Stories\VkStoriesContextFactory;
use App\Services\Vk\Stories\VkStoriesGenerator;
use App\Services\Vk\Stories\VkStoryPoster;
use App\Services\Vk\VkApiService;
use App\Services\Vk\VkCreationAttempt;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use VK\Exceptions\VKApiException;

class CreateVkLoopStoryJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use MarksPublicationTaskFailedOnJobFailure;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public int $timeout = 180;

    public function __construct(
        private readonly int $taskId
    ) {}

    public function handle(VkApiService $vkApi,
        PublicationTaskDependencyResolver $taskDependencyResolver,
        TaskDispatcher $taskDispatcher): void
    {
        $task = PublicationTask::findOrFail($this->taskId);

        $attempt = new VkCreationAttempt($task);
        if (! $attempt->claim()) {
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
                throw new NotFoundException('Оффер не найден');
            }

            $existingLoop = VkLoopStory::query()->where('task_id', $task->id)->first();
            $publishedAt = $existingLoop?->last_published_at?->toDateTimeString() ?? $attempt->confirmed('story');
            if ($publishedAt === null) {
                $agent = $offer->agent;
                /** @var VkUser|null $vkUser */
                $vkUser = $agent?->vkUser;

                if (! $vkUser || $vkUser->getToken() === '') {
                    throw new NotFoundException('Для агента не задан токен');
                }

                $vkApi->setToken($vkUser->getToken());

                if (! $vkApi->wallPostExists($post->getFullId())) {
                    throw new NotFoundException('Пост удалён или не найден во ВКонтакте');
                }

                $context = (new VkStoriesContextFactory)->getContext((int) $post->id);
                $template = $this->resolveTemplate($context);
                $image = app(VkStoriesGenerator::class)->generate($context, $template);

                try {
                    $res = (new VkStoryPoster)->post(
                        $vkApi,
                        $post->getFullId(),
                        $image,
                        $attempt->beginStory(...),
                    );

                    if (! VkApiService::isStorySaveSuccessful($res)) {
                        throw new VkStoryNotSavedException('ВКонтакте не сохранил историю (count = 0).');
                    }
                    $publishedAt = now()->toDateTimeString();
                    $attempt->confirm('story', $publishedAt);
                } catch (VkStoryNotSavedException $e) {
                    if ($e::class === VkStoryNotSavedException::class) {
                        $attempt->reject('story');
                    }

                    throw $e;
                } catch (VKApiException $e) {
                    $attempt->reject('story');

                    throw $e;
                } finally {
                    if (is_string($image) && $image !== '' && is_file($image)) {
                        try {
                            unlink($image);
                        } catch (\Throwable) {
                        }
                    }
                }
            }

            if ($existingLoop === null) {
                $loop = VkLoopStory::updateOrCreate(
                    ['offer_id' => $offer->id],
                    [
                        'task_id' => $this->taskId,
                        'is_active' => true,
                        'last_published_at' => $publishedAt,
                        'last_attempt_at' => $publishedAt,
                        'next_attempt_at' => \Illuminate\Support\Carbon::parse($publishedAt)->addDays(3),
                    ]
                );
                // Завершение цикла могло отработать, пока ВК подтверждал публикацию.
                if (OfferSnapshots::archivedSince($offer)) {
                    $loop->update(['is_active' => false, 'next_attempt_at' => null]);
                }
            }

            $task->update(['status' => PublicationTaskStatus::SUCCESS, 'error' => null]);

            Log::channel('job')->info('Loop-история по офферу опубликована', [
                'offer_id' => $offer->id,
                'post_id' => $post->id,
            ]);

            try {
                $taskDependencyResolver->release($this->taskId);
                $taskDispatcher->dispatch($task->publication_id);
            } catch (\Throwable $e) {
                Log::channel($task->type->logChannel())->error($e->getMessage(), [
                    'task_id' => $this->taskId,
                    'exception' => $e,
                ]);
                Log::channel('job')->warning('Loop-история опубликована, но не удалось продолжить цепочку задач', [
                    'task_id' => $this->taskId,
                ]);
            }
        } catch (StoryPublicationSkippedException $e) {
            $attempt->fail($e->getMessage());
            Log::channel($task->type->logChannel())->warning($e->getMessage(), ['exception' => $e, 'task_id' => $this->taskId]);
            Log::channel('job')->warning('Публикация loop-истории пропущена', ['task_id' => $this->taskId]);
        } catch (VkStoryNotSavedException $e) {
            $attempt->fail($e->getMessage());
            Log::channel($task->type->logChannel())->error($e->getMessage(), ['exception' => $e, 'task_id' => $this->taskId]);
            Log::channel('job')->warning('Ошибка публикации loop-истории по офферу', ['task_id' => $this->taskId]);
        } catch (NotFoundException $e) {
            $attempt->fail($e->getMessage());
            Log::channel('job')->warning('Ошибка публикации loop-истории по офферу', ['task_id' => $this->taskId]);
            Log::channel($task->type->logChannel())->error($e->getMessage(), ['exception' => $e, 'task_id' => $this->taskId]);
        } catch (VKApiException $e) {
            $attempt->fail($e->getMessage());
            Log::channel($task->type->logChannel())->error($e->getMessage(), [
                'exception' => $e,
                'task_id' => $this->taskId,
                'error_code' => $e->getErrorCode(),
                'error_message' => $e->getErrorMessage() ?? '',
                'description' => $e->getDescription(),
                'vk_error' => $e->getError(),
            ]);
            Log::channel('job')->warning('Ошибка публикации loop-истории по офферу', ['task_id' => $this->taskId]);
        } catch (\Throwable $e) {
            $attempt->fail($e->getMessage());
            Log::channel($task->type->logChannel())->error($e->getMessage(), [
                'task_id' => $this->taskId,
                'exception' => $e,
            ]);
            Log::channel('job')->warning('Ошибка публикации loop-истории по офферу', ['task_id' => $this->taskId]);
        }
    }

    private function resolveTemplate(VkStoriesContext $context): VkStoriesTemplateInterface
    {
        return match ($context->deal) {
            Deal::SALE => new SaleStoriesTemplate,
            Deal::RENT_OUT => new RentStoriesTemplate,
            default => throw new \RuntimeException('Неподдерживаемый тип сделки для истории: '.$context->getDeal()),
        };
    }
}
