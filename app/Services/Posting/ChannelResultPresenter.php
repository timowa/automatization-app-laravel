<?php

declare(strict_types=1);

namespace App\Services\Posting;

use App\Enums\PublicationTaskStatus;
use App\Models\Offer;
use App\Models\Publication;

final class ChannelResultPresenter
{
    public function __construct(private ChannelRegistry $channels) {}

    public function present(Offer $offer): array
    {
        return $offer->publications->map(function (Publication $publication): array {
            $state = $publication->state;
            $partial = false;
            $reason = $publication->reason;
            if ($state === 'tasks') {
                $tasks = $publication->tasks;
                if ($tasks->contains('status', PublicationTaskStatus::FAILED)) {
                    $state = 'failed';
                    $partial = $tasks->contains('status', PublicationTaskStatus::SUCCESS);
                } elseif ($tasks->isEmpty()) {
                    $state = 'failed';
                    $reason = 'Задачи публикации не найдены';
                } elseif ($cancelled = $tasks->firstWhere('status', PublicationTaskStatus::CANCELLED)) {
                    $state = 'cancelled';
                    $reason = $cancelled->error;
                } elseif ($tasks->every(fn ($task) => $task->status === PublicationTaskStatus::SKIPPED)) {
                    $state = 'not_required';
                } elseif ($tasks->every(fn ($task) => $task->status->fulfilled())) {
                    $state = $reason === null ? 'success' : 'skipped';
                }
            }

            return [
                'channel' => $publication->channel,
                'label' => $this->channels->definitions()[$publication->channel]['label'] ?? $publication->channel,
                'state' => $state,
                'status' => match (true) {
                    $partial => 'Выполнено с ошибками',
                    $state === 'success' => 'Выполнено',
                    $state === 'not_required' => 'Не требовалось',
                    $state === 'cancelled' => 'Отменено',
                    default => 'Не выполнено',
                },
                'reason' => $reason,
                'retry_url' => in_array($state, ['planning_failed', 'failed'], true)
                    ? route('offers.channels.retry', [$publication->offer_id, $publication->channel]) : null,
            ];
        })->all();
    }
}
