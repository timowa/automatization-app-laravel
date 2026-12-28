<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\OfferStatus;
use App\Enums\PublicationTaskStatus;
use App\Enums\PublicationTaskType;
use App\Jobs\Concerns\DefersVkFloodControlledTask;
use App\Jobs\Concerns\MarksPublicationTaskFailedOnJobFailure;
use App\Models\PublicationTask;
use App\Services\OfferSnapshots;
use App\Services\Posting\ChannelRegistry;
use App\Services\Vk\Video\DeleteVkArchiveVideo;
use App\Services\Vk\Video\VideoOperationFailed;
use App\Services\Vk\Video\VkVideoSettings;
use App\Services\Vk\VkCreationAttempt;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;
use VK\Exceptions\VKApiException;

final class DeleteVideosFromArchivePost implements ShouldQueue
{
    use DefersVkFloodControlledTask;
    use MarksPublicationTaskFailedOnJobFailure;
    use Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public function __construct(private readonly int $taskId, private readonly int $floodAttempt = 0) {}

    public function handle(VkVideoSettings $settings, DeleteVkArchiveVideo $videos, ChannelRegistry $channels): void
    {
        $task = PublicationTask::findOrFail($this->taskId);
        $attempt = new VkCreationAttempt($task);
        if (! $attempt->claim($this->floodAttempt)) {
            return;
        }

        try {
            if (! $settings->get()['delete_on_archive']) {
                $task->update(['status' => PublicationTaskStatus::SKIPPED, 'error' => 'Удаление видео отключено в настройках.']);

                return;
            }

            $offer = $task->publication->offer;
            if ($reason = $channels->disabledReason('vk', $offer->agent)) {
                $task->update(['status' => PublicationTaskStatus::SKIPPED, 'error' => $reason]);

                return;
            }
            $latestStatus = OfferSnapshots::accepted()->where('snapshot.code', $offer->code)
                ->latest('snapshot.id')->value('snapshot.status');
            if ($offer->status() !== OfferStatus::ARCHIVE || (int) $latestStatus !== OfferStatus::ARCHIVE->value) {
                $task->update(['status' => PublicationTaskStatus::CANCELLED, 'error' => 'Объект больше не в архиве.']);

                return;
            }

            $prefix = PublicationTaskType::VK_DELETE_ARCHIVE_VIDEO->value.':';
            $uploadId = (int) substr($task->action_key, strlen($prefix));
            $video = $videos->execute($uploadId, $offer->code);
            if ($video === null) {
                $task->update(['status' => PublicationTaskStatus::SKIPPED, 'error' => 'Видео не было загружено во ВКонтакте.']);

                return;
            }

            $task->update(['status' => PublicationTaskStatus::SUCCESS, 'external_id' => $video, 'error' => null]);
            Log::channel('job')->info('VK: Видео архивного объекта удалено', ['task_id' => $task->id, 'video' => $video]);
        } catch (Throwable $error) {
            $reason = $error instanceof VideoOperationFailed ? $error->reason : 'vk_delete_failed';
            if ($reason === 'video_still_in_use') {
                $task->update(['status' => PublicationTaskStatus::SKIPPED, 'error' => 'Видео используется объектом вне архива.']);

                return;
            }
            if ($reason === 'upload_in_progress' && $this->floodAttempt < 4) {
                $this->scheduleRetry($task, $this->floodAttempt + 1, 60);

                return;
            }
            if ($this->deferOnFlood($task, $error)) {
                return;
            }

            $attempt->fail(match ($reason) {
                'video_owner_unavailable' => 'Нет доступа к странице владельца видео.',
                'video_id_unconfirmed' => 'ВКонтакте не подтвердил номер видео. Нужна проверка на странице владельца.',
                'upload_in_progress' => 'Загрузка видео ещё выполняется.',
                default => 'Не удалось подтвердить удаление видео во ВКонтакте.',
            });
            Log::channel($task->type->logChannel())->warning('Не удалось удалить видео', [
                'task_id' => $task->id,
                'code' => $error instanceof VKApiException ? $error->getErrorCode() : $reason,
            ]);
            Log::channel('job')->warning('VK: Ошибка удаления видео архивного объекта', ['task_id' => $task->id]);
        }
    }
}
