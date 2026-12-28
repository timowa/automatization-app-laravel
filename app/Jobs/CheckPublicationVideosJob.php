<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\PublicationTaskStatus;
use App\Enums\PublicationTaskType;
use App\Models\PublicationTask;
use App\Scenarios\TaskDispatcher;
use App\Services\Posting\PostingTaskGate;
use App\Services\Vk\Video\RegisterVkVideoSources;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class CheckPublicationVideosJob implements ShouldQueue
{
    use Queueable;

    public function __construct(private readonly int $taskId) {}

    public function failed(): void
    {
        $task = PublicationTask::find($this->taskId);
        if ($task?->status === PublicationTaskStatus::QUEUED) {
            $task->update(['status' => PublicationTaskStatus::FAILED, 'error' => 'Не удалось подготовить загрузку видео.']);
            Log::channel($task->type->logChannel())->warning('Не удалось подготовить загрузку видео', [
                'task_id' => $task->id,
            ]);
        }
    }

    public function handle(PostingTaskGate $gate, RegisterVkVideoSources $vk, TaskDispatcher $dispatcher): void
    {
        DB::transaction(function () use ($gate, $vk): void {
            $task = PublicationTask::lockForUpdate()->findOrFail($this->taskId);
            if ($task->status !== PublicationTaskStatus::QUEUED) {
                return;
            }

            if ($task->type === PublicationTaskType::OK_CHECK_VIDEOS) {
                $task->update(['status' => PublicationTaskStatus::SKIPPED, 'error' => 'Загрузка видео в Одноклассники ещё не настроена.']);

                return;
            }
            if (! $gate->check($task, logFailure: true)) {
                return;
            }

            $publication = $task->publication;
            $offer = $publication->offer;
            $sources = $offer->payload['video_sources'] ?? [];
            $type = PublicationTaskType::VK_UPLOAD_VIDEO;
            $uploads = $sources !== [] ? $vk->record($offer, $publication) : [];
            $keys = [];
            foreach ($sources as $index => $source) {
                if (! isset($uploads[$index])) {
                    continue;
                }

                $hash = hash('sha256', $source['url']);
                $key = $type->value.':'.$hash;
                if (isset($keys[$key])) {
                    continue;
                }

                $publication->tasks()->firstOrCreate(['action_key' => $key], [
                    'type' => $type,
                    'status' => PublicationTaskStatus::WAITING,
                    'dependent_task_id' => $task->id,
                    'operation' => 'video',
                    'destination' => 'profile',
                    'result' => [
                        'source_index' => $index,
                        'source_hash' => $hash,
                        'upload_id' => $uploads[$index],
                    ],
                ]);
                $keys[$key] = $key;
            }

            $publication->update(['metadata' => [
                ...($publication->metadata ?? []),
                'expected_actions' => array_values(array_unique([
                    ...($publication->metadata['expected_actions'] ?? []), ...$keys,
                ])),
            ]]);
            $task->update(['status' => PublicationTaskStatus::SUCCESS]);
            Log::channel('job')->info(strtoupper($publication->channel).': Видео объекта проверены', [
                'task_id' => $task->id, 'videos' => count($keys),
            ]);
        }, 3);

        $dispatcher->dispatch(PublicationTask::findOrFail($this->taskId)->publication_id);
    }
}
