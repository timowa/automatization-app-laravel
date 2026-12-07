<?php

declare(strict_types=1);

namespace App\Services\Posting;

use App\Enums\PublicationTaskStatus;
use App\Models\Offer;
use App\Models\OfferChannelRun;
use App\Models\PublicationTask;
use App\Services\PublicationTaskErrorPresenter;

final class ChannelResultPresenter
{
    public function __construct(private ChannelRegistry $channels, private PublicationTaskErrorPresenter $errors) {}

    public function present(Offer $offer): array
    {
        return $offer->channelRuns->map(function (OfferChannelRun $run) use ($offer): array {
            $state = $run->state;
            $reason = $run->reason;
            if ($state === 'vk_tasks') {
                $tasks = $offer->publication?->tasks ?? collect();
                $failed = $tasks->filter(fn (PublicationTask $task) => $task->status === PublicationTaskStatus::FAILED);
                if ($failed->isNotEmpty()) {
                    $state = 'failed';
                    $reason = $failed->map(fn (PublicationTask $task) => $task->type->label().' — '.$this->errors->present($task->error))->implode(', ');
                } elseif ($tasks->isEmpty()) {
                    $state = 'failed';
                    $reason = 'Задачи публикации не найдены';
                } elseif ($tasks->every(fn (PublicationTask $task) => $task->status === PublicationTaskStatus::SUCCESS)) {
                    $state = $reason === null ? 'success' : 'skipped';
                }
            }

            return [
                'channel' => $run->channel,
                'label' => $this->channels->definitions()[$run->channel]['label'] ?? $run->channel,
                'state' => $state,
                'status' => match ($state) {
                    'success' => 'Выполнено',
                    'skipped' => 'Пропущено',
                    'failed', 'planning_failed' => 'Ошибка',
                    default => 'В работе',
                },
                'reason' => $reason,
                'retry_url' => $run->state === 'planning_failed' || ($run->channel !== 'vk' && $run->state === 'failed')
                    ? route('offers.channels.retry', [$offer, $run->channel])
                    : null,
            ];
        })->all();
    }
}
