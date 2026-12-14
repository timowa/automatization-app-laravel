<?php

declare(strict_types=1);

namespace App\Services\Posting;

use App\Enums\PublicationTaskStatus;
use App\Models\Offer;
use App\Models\Publication;
use App\Services\PublicationTaskErrorPresenter;

final class ChannelResultPresenter
{
    public function __construct(private ChannelRegistry $channels, private PublicationTaskErrorPresenter $errors) {}

    public function present(Offer $offer): array
    {
        return $offer->publications->map(function (Publication $publication): array {
            $state = $publication->state;
            $reason = $publication->reason;
            $partiallyCompleted = false;
            if ($state === 'tasks') {
                $tasks = $publication->tasks;
                $failed = $tasks->where('status', PublicationTaskStatus::FAILED);
                if ($failed->isNotEmpty()) {
                    $state = 'failed';
                    $partiallyCompleted = $tasks->contains('status', PublicationTaskStatus::SUCCESS);
                    $reason = $failed->map(fn ($task) => $task->type->label().' — '.$this->errors->present($task->error))->implode(', ');
                } elseif ($tasks->isEmpty()) {
                    $state = 'failed';
                    $reason = 'Задачи публикации не найдены';
                } elseif ($tasks->every(fn ($task) => $task->status === PublicationTaskStatus::SUCCESS)) {
                    $state = $reason === null ? 'success' : 'skipped';
                }
            }

            return [
                'channel' => $publication->channel,
                'label' => $this->channels->definitions()[$publication->channel]['label'] ?? $publication->channel,
                'state' => $state,
                'summary_status' => match (true) {
                    $state === 'success' => 'Выполнено',
                    $partiallyCompleted => 'Были ошибки',
                    default => 'Не выполнено',
                },
                'status' => match ($state) {
                    'success' => 'Выполнено', 'skipped' => 'Пропущено',
                    'failed', 'planning_failed' => 'Ошибка', default => 'В работе',
                },
                'reason' => $reason,
                'retry_url' => in_array($state, ['planning_failed', 'failed'], true)
                    ? route('offers.channels.retry', [$publication->offer_id, $publication->channel]) : null,
            ];
        })->all();
    }
}
