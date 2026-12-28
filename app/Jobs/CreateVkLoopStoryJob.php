<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\PublicationTaskStatus;
use App\Enums\PublicationTaskType;
use App\Exceptions\NotFoundException;
use App\Helpers\PublicationTaskDependencyResolver;
use App\Jobs\Concerns\MarksPublicationTaskFailedOnJobFailure;
use App\Models\PublicationTask;
use App\Models\VkLoopStory;
use App\Models\VkWallPost;
use App\Scenarios\TaskDispatcher;
use App\Services\OfferSnapshots;
use App\Services\Posting\PostingTaskGate;
use App\Services\Vk\VkCreationAttempt;
use App\Services\Vk\Stories\VkLoopStoryBanner;
use App\Services\Vk\Stories\VkStoryPoster;
use App\Services\Vk\VkApiService;
use App\Services\Vk\VkImageSaveUncertain;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class CreateVkLoopStoryJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use MarksPublicationTaskFailedOnJobFailure;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public int $timeout = 180;

    public function __construct(private readonly int $taskId) {}

    public function handle(
        VkApiService $vkApi,
        PublicationTaskDependencyResolver $taskDependencyResolver,
        TaskDispatcher $taskDispatcher,
    ): void {
        $task = PublicationTask::findOrFail($this->taskId);
        $offerCode = $task->publication?->offer?->code;
        $banners = app(VkLoopStoryBanner::class);

        try {
            if ($offerCode === null) {
                throw new NotFoundException('Оффер не найден');
            }

            $published = $banners->synchronized($offerCode, function () use ($task, $vkApi, $banners, $offerCode): bool {
                $task->refresh();
                $attempt = new VkCreationAttempt($task);
                if (! $attempt->claim() || ! app(PostingTaskGate::class)->check($task)) {
                    return false;
                }

                $stopped = DB::table('publication_tasks')
                    ->join('publications', 'publications.id', '=', 'publication_tasks.publication_id')
                    ->join('offers', 'offers.id', '=', 'publications.offer_id')
                    ->where('offers.code', $offerCode)
                    ->where('offers.id', '>=', $task->publication->offer_id)
                    ->where('publication_tasks.id', '>', $task->id)
                    ->where('publication_tasks.type', PublicationTaskType::VK_END_LOOP_STORY->value)
                    ->where('publication_tasks.result->vk_loops_stopped', true)
                    ->exists();
                if ($stopped) {
                    throw new NotFoundException('Цикл истории уже остановлен');
                }

                $post = VkWallPost::find($task->parentTask?->external_id);
                if (! $post || (int) $post->offer_id !== (int) $task->publication->offer_id) {
                    throw new NotFoundException('Пост не найден');
                }

                $offer = $post->offer;
                $loop = VkLoopStory::firstOrCreate(
                    ['task_id' => $task->id, 'offer_id' => $offer->id],
                    ['is_active' => false, 'banner_post_id' => $post->id],
                );

                if ($loop->stopped_by_task_id !== null) {
                    throw new NotFoundException('Цикл истории уже остановлен');
                }

                $publishedAt = $loop->last_published_at?->toDateTimeString() ?? $attempt->confirmed('story');
                if ($publishedAt === null && $loop->vk_save_pending) {
                    throw new VkImageSaveUncertain('Результат сохранения истории ВКонтакте не подтверждён');
                }

                if ($publishedAt === null) {
                    $vkUser = $offer?->agent?->vkUser;
                    if (! $vkUser || $vkUser->getToken() === '') {
                        throw new NotFoundException('Для агента не задан токен');
                    }

                    $vkApi->setToken($vkUser->getToken());
                    if (! $vkApi->wallPostExists($post->getFullId())) {
                        throw new NotFoundException('Пост удалён или не найден во ВКонтакте');
                    }

                    [$image, $reused] = $banners->getOrCreate($loop, $post);
                    app(VkStoryPoster::class)->post($vkApi, $post->getFullId(), $image, $attempt->beginStory(...), [
                        'task_id' => $task->id,
                        'offer_code' => $offerCode,
                        'loop_story_id' => $loop->id,
                        'reused_banner' => $reused,
                        'before_save' => fn () => $loop->update(['vk_save_pending' => true]),
                        'save_rejected' => function () use ($loop, $attempt): void {
                            $loop->update(['vk_save_pending' => false]);
                            $attempt->reject('story');
                        },
                    ]);
                    $publishedAt = now()->toDateTimeString();
                    $attempt->confirm('story', $publishedAt);
                }

                DB::transaction(function () use ($loop, $task, $offer, $publishedAt): void {
                    $active = ! OfferSnapshots::archivedSince($offer) && ! OfferSnapshots::superseded($offer);
                    $loop->update([
                        'is_active' => $active,
                        'last_published_at' => $publishedAt,
                        'last_attempt_at' => $publishedAt,
                        'next_attempt_at' => $active ? \Illuminate\Support\Carbon::parse($publishedAt)->addDays(3) : null,
                        'vk_save_pending' => false,
                    ]);
                    $task->update(['status' => PublicationTaskStatus::SUCCESS, 'error' => null]);
                });

                Log::channel('job')->info('VK: Циклическая история опубликована', [
                    'offer_id' => $offer->id,
                    'post_id' => $post->id,
                ]);

                return true;
            });
        } catch (\Throwable $e) {
            $error = $e->getMessage() === VkCreationAttempt::UNCERTAIN ? VkCreationAttempt::UNCERTAIN : VkStoryPoster::safeFailure($e);
            (new VkCreationAttempt($task))->fail($error);
            Log::channel($task->type->logChannel())->warning($error, ['task_id' => $this->taskId]);
            Log::channel('job')->warning('VK: Ошибка публикации циклической истории', ['task_id' => $this->taskId]);

            return;
        }

        if ($published) {
            try {
                $taskDependencyResolver->release($this->taskId);
                $taskDispatcher->dispatch($task->publication_id);
            } catch (\Throwable $e) {
                Log::channel($task->type->logChannel())->error('Не удалось продолжить цепочку задач', [
                    'task_id' => $task->id, 'exception' => $e,
                ]);
            }
        }
    }
}
