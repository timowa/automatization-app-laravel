<?php

declare(strict_types=1);

namespace App\Services\Posting;

use App\Enums\PublicationTaskStatus;
use App\Enums\PublicationTaskType;
use App\Helpers\PublicationTaskDependencyResolver;
use App\Models\PublicationTask;
use App\Services\OfferSnapshots;
use App\Services\Ok\OkPublicationAccess;
use Illuminate\Support\Facades\Log;

final class PostingTaskGate
{
    private const ARCHIVED = 'Объект перенесён в архив. Публикация истории остановлена.';

    private const OUTDATED = 'Отправка отменена. Данные объекта изменились или ещё не готовы.';

    public function __construct(
        private readonly ChannelRegistry $channels,
        private readonly PublicationTaskDependencyResolver $dependencies,
        private readonly OkPublicationAccess $okAccess,
    ) {}

    public function reason(PublicationTask $task, bool $includeVideoOrder = true): ?string
    {
        return $this->dependencies->blocker($task, includeVideoOrder: $includeVideoOrder)
            ?? $this->accessReason($task);
    }

    private function accessReason(PublicationTask $task): ?string
    {
        if (in_array($task->type, [PublicationTaskType::VK_END_LOOP_STORY, PublicationTaskType::VK_DELETE_ARCHIVE_VIDEO], true)) {
            return null;
        }

        if (in_array($task->type, [PublicationTaskType::VK_STORY, PublicationTaskType::VK_LOOP_STORY], true)
            && ($offer = $task->publication?->offer) && OfferSnapshots::archivedSince($offer)) {
            return self::ARCHIVED;
        }

        $offer = $task->publication->offer;
        $channel = $task->publication->channel;
        $agent = $offer?->agent;
        if ($reason = $this->channels->disabledReason($channel, $agent)) {
            return $reason;
        }
        if ($offer && ($offer->is_draft || OfferSnapshots::superseded($offer))) {
            return self::OUTDATED;
        }
        if ($channel === 'ok') {
            return $this->okAccess->reason($task);
        }
        if ($channel === 'vk') {
            $user = $agent?->vkUser;
            if (! $user || ! $user->is_token_available || blank($user->getToken())) {
                return 'Нет доступа к странице. Агенту нужно заново подключить ВКонтакте.';
            }
        }

        return null;
    }

    public function check(PublicationTask $task, bool $logFailure = false): bool
    {
        if ($task->dependent_task_id && $this->dependencies->blocker($task) !== null) {
            $task->update(['status' => PublicationTaskStatus::WAITING]);

            return false;
        }
        $reason = $this->accessReason($task);
        if ($reason === null) {
            return true;
        }

        if (in_array($reason, [self::ARCHIVED, self::OUTDATED], true)) {
            $this->dependencies->cancelBranch($task, $reason);
        } else {
            $task->update(['status' => PublicationTaskStatus::FAILED, 'error' => $reason]);
            if ($logFailure) {
                Log::channel($task->type->logChannel())->warning($reason, ['task_id' => $task->id]);
            }
        }
        Log::channel('job')->warning(strtoupper($task->publication->channel).': '.$task->type->label().' — выполнение остановлено', ['task_id' => $task->id]);

        return false;
    }
}
