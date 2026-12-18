<?php

declare(strict_types=1);

namespace App\Services\Posting;

use App\Enums\PublicationTaskStatus;
use App\Enums\PublicationTaskType;
use App\Models\PublicationTask;
use App\Services\OfferSnapshots;
use Illuminate\Support\Facades\Log;

final class PostingTaskGate
{
    public function __construct(private ChannelRegistry $channels) {}

    public function reason(PublicationTask $task): ?string
    {
        if ($task->type === PublicationTaskType::VK_END_LOOP_STORY) {
            return null;
        }

        if (in_array($task->type, [PublicationTaskType::VK_STORY, PublicationTaskType::VK_LOOP_STORY], true)
            && ($offer = $task->publication?->offer) && OfferSnapshots::archivedSince($offer)) {
            return 'Объект перенесён в архив. Публикация истории остановлена.';
        }

        return $this->channels->disabledReason($task->publication->channel, $task->publication?->offer?->agent);
    }

    public function check(PublicationTask $task): bool
    {
        $reason = $this->reason($task);
        if ($reason === null) {
            return true;
        }

        $task->update(['status' => PublicationTaskStatus::FAILED, 'error' => $reason]);
        Log::channel('job')->warning('Отправка задачи остановлена', ['task_id' => $task->id]);

        return false;
    }
}
