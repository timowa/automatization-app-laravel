<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\PublicationTaskStatus;
use App\Exceptions\NotFoundException;
use App\Jobs\Concerns\MarksPublicationTaskFailedOnJobFailure;
use App\Models\PublicationTask;
use App\Models\VkLoopStory;
use App\Services\Vk\Stories\VkLoopStoryBanner;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class EndVkLoopStoryJob implements ShouldQueue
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

    public function handle(): void
    {
        $task = PublicationTask::findOrFail($this->taskId);

        try {
            $offer = $task->publication?->offer;
            if (! $offer) {
                throw new NotFoundException('Оффер не найден');
            }

            $banners = app(VkLoopStoryBanner::class);
            $stopped = $banners->synchronized($offer->code, function () use ($task, $offer, $banners): bool {
                $task->refresh();
                $alreadyStopped = $task->result['vk_loops_stopped'] ?? false;
                if ($task->status !== PublicationTaskStatus::QUEUED
                    && ! ($alreadyStopped && $task->status === PublicationTaskStatus::FAILED)) {
                    return false;
                }

                DB::transaction(function () use ($task, $offer, $alreadyStopped): void {
                    if (! $alreadyStopped) {
                        $offerIds = DB::table('offers')->where('code', $offer->code)->where('id', '<=', $offer->id)->select('id');
                        DB::table('vk_loop_stories')
                            ->whereIn('offer_id', $offerIds)
                            ->whereNull('stopped_by_task_id')
                            ->update(['is_active' => false, 'next_attempt_at' => null, 'stopped_by_task_id' => $task->id]);
                    }

                    $task->update([
                        'status' => PublicationTaskStatus::PROCESSING,
                        'result' => array_replace($task->result ?? [], ['vk_loops_stopped' => true]),
                    ]);
                });

                $failed = 0;
                foreach (VkLoopStory::query()->where('stopped_by_task_id', $task->id)->whereNotNull('banner_path')->cursor() as $loop) {
                    try {
                        $banners->delete($loop);
                    } catch (\Throwable $e) {
                        $failed++;
                        Log::channel('vk-stories')->warning('Не удалось удалить баннер остановленной истории', [
                            'task_id' => $task->id,
                            'offer_code' => $offer->code,
                            'loop_story_id' => $loop->id,
                            'failure' => $e::class,
                        ]);
                    }
                }

                if ($failed > 0) {
                    throw new RuntimeException('Циклы остановлены. Осталось удалить баннеров: '.$failed);
                }

                $task->update(['status' => PublicationTaskStatus::SUCCESS, 'error' => null]);

                return true;
            });
        } catch (\Throwable $e) {
            $error = ($task->result['vk_loops_stopped'] ?? false)
                ? 'Циклы остановлены, очистку баннеров нужно повторить'
                : 'Не удалось остановить циклическую историю';
            $task->update(['status' => PublicationTaskStatus::FAILED, 'error' => $error]);
            Log::channel($task->type->logChannel())->error($error, [
                'task_id' => $this->taskId,
                'failure' => $e::class,
            ]);
            Log::channel('job')->warning('VK: Ошибка остановки циклической истории', ['task_id' => $this->taskId]);

            return;
        }

        if ($stopped) {
            Log::channel('job')->info('VK: Циклические истории остановлены', [
                'offer_id' => $offer->id,
                'code' => $offer->code,
            ]);
        }
    }
}
