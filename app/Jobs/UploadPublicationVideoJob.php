<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\PublicationTaskStatus;
use App\Enums\PublicationTaskType;
use App\Jobs\Concerns\MarksPublicationTaskFailedOnJobFailure;
use App\Models\PublicationTask;
use App\Scenarios\TaskDispatcher;
use App\Services\Posting\PostingTaskGate;
use App\Services\Vk\Video\ProcessVkVideo;
use App\Services\Vk\Video\VideoOperationFailed;
use App\Services\Vk\Video\VkVideoSettings;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class UploadPublicationVideoJob implements ShouldQueue
{
    use InteractsWithQueue, MarksPublicationTaskFailedOnJobFailure, Queueable;

    public int $timeout = 210;

    public bool $failOnTimeout = true;

    private Carbon $deadline;

    public function __construct(private readonly int $taskId)
    {
        $this->deadline = now()->addHours(4);
    }

    public function retryUntil(): Carbon
    {
        return $this->deadline;
    }

    public function handle(PostingTaskGate $gate, ProcessVkVideo $vk, TaskDispatcher $dispatcher): void
    {
        $task = PublicationTask::findOrFail($this->taskId);
        if (! in_array($task->status, [PublicationTaskStatus::QUEUED, PublicationTaskStatus::PROCESSING], true)) {
            return;
        }
        if ($task->type === PublicationTaskType::OK_UPLOAD_VIDEO) {
            $task->update(['status' => PublicationTaskStatus::SKIPPED, 'error' => 'Загрузка видео в Одноклассники ещё не настроена.']);
            $dispatcher->dispatch($task->publication_id);

            return;
        }
        if (! $gate->check($task, logFailure: true)) {
            return;
        }
        $task->update(['status' => PublicationTaskStatus::PROCESSING]);

        try {
            $id = $this->processVk($task, $vk);
            if (is_int($id)) {
                $this->release($id);

                return;
            }
            $task->update(['status' => PublicationTaskStatus::SUCCESS, 'external_id' => $id, 'error' => null]);
            Log::channel('job')->info(strtoupper($task->publication->channel).': Видео загружено или уже существует', [
                'task_id' => $task->id, 'video_id' => $id,
            ]);
        } catch (Throwable $error) {
            $reason = $error instanceof VideoOperationFailed ? $error->reason : 'video_upload_failed';
            $task->update(['status' => PublicationTaskStatus::FAILED, 'error' => $reason]);
            Log::channel($task->type->logChannel())->warning('Загрузка видео остановлена', [
                'task_id' => $task->id, 'code' => $reason,
            ]);
        }

        $dispatcher->dispatch($task->publication_id);
    }

    private function processVk(PublicationTask $task, ProcessVkVideo $vk): string|int
    {
        $id = (int) $task->result['upload_id'];
        $query = DB::table('vk_video_uploads')->where('id', $id);
        $owner = (int) $task->publication->offer->agent?->vkUser?->vk_user_id;
        if ($owner <= 0 || (int) (clone $query)->value('owner_id') !== $owner) {
            throw new VideoOperationFailed('assignment_or_access_changed');
        }
        if (! app(VkVideoSettings::class)->get()['upload_enabled']) {
            throw new VideoOperationFailed('upload_paused');
        }

        $vk->execute($id);
        $row = $query->sole();
        if ($row->phase === 'complete' && $row->confirmed_at !== null) {
            return (string) $row->video_id;
        }
        if ($row->next_at === null) {
            throw new VideoOperationFailed($row->error_code ?? 'video_upload_stopped');
        }

        $next = Carbon::parse($row->next_at)->getTimestamp();
        $lease = $row->lease_until === null ? 0 : Carbon::parse($row->lease_until)->getTimestamp();

        return max(0, $next - now()->timestamp, $lease - now()->timestamp);
    }
}
