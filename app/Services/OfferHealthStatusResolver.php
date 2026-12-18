<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\PublicationTaskStatus;
use App\Models\Offer;
use App\Models\PublicationTask;

final class OfferHealthStatusResolver
{
    public const STATUS_OK = 'ok';

    public const STATUS_WARNING = 'warning';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_DRAFT = 'draft';

    public const DRAFT_TOOLTIP = 'Ожидает фото или видео';

    public function __construct(
        private readonly PublicationTaskErrorPresenter $errorPresenter = new PublicationTaskErrorPresenter,
    ) {}

    /**
     * @return array{status: string, tooltip: string, can_retry: bool}
     */
    public function resolve(Offer $offer, bool $hasNewerOffer = false): array
    {
        if ($offer->is_draft) {
            return [
                'status' => self::STATUS_DRAFT,
                'tooltip' => $hasNewerOffer ? 'Получена более свежая запись об объекте' : self::DRAFT_TOOLTIP,
                'can_retry' => false,
            ];
        }

        $publications = $offer->publications;
        $tasks = $publications->flatMap(fn ($publication) => $publication->tasks);

        $failedTasks = $tasks->filter(
            fn (PublicationTask $task): bool => $task->status === PublicationTaskStatus::FAILED
        );

        $inProgress = $tasks->filter(
            fn (PublicationTask $task): bool => in_array(
                $task->status,
                [
                    PublicationTaskStatus::PENDING,
                    PublicationTaskStatus::QUEUED,
                    PublicationTaskStatus::PROCESSING,
                    PublicationTaskStatus::WAITING,
                ],
                true
            )
        );

        $canRetry = $failedTasks->isNotEmpty();

        if ($offer->skip_reason) {
            return [
                'status' => self::STATUS_WARNING,
                'tooltip' => (string) $offer->skip_reason,
                'can_retry' => $canRetry,
            ];
        }

        if ($offer->posting_pending || $publications->contains('state', 'planning')) {
            return ['status' => self::STATUS_PROCESSING, 'tooltip' => 'Публикации ещё выполняются', 'can_retry' => $canRetry];
        }
        if ($publications->contains(fn ($publication) => in_array($publication->state, ['failed', 'planning_failed'], true))) {
            return ['status' => self::STATUS_WARNING, 'tooltip' => 'На одной или нескольких площадках произошла ошибка', 'can_retry' => $canRetry];
        }
        if ($tasks->isEmpty()) {
            return [
                'status' => self::STATUS_WARNING,
                'tooltip' => 'Оффер записан, но задачи не были созданы',
                'can_retry' => false,
            ];
        }

        $unfinished = $tasks->filter(
            fn (PublicationTask $task): bool => ! $task->status->fulfilled()
        );

        if ($unfinished->isEmpty()) {
            return [
                'status' => self::STATUS_OK,
                'tooltip' => $tasks->contains('status', PublicationTaskStatus::SKIPPED)
                    ? 'Часть действий не требовалась' : 'Все задачи выполнены успешно',
                'can_retry' => false,
            ];
        }

        if ($failedTasks->isNotEmpty()) {
            $parts = [];
            foreach ($failedTasks as $task) {
                $parts[] = sprintf(
                    '%s не выполнен: %s',
                    $task->type->label(),
                    $this->errorPresenter->present($task->error)
                );
            }

            return [
                'status' => self::STATUS_WARNING,
                'tooltip' => implode('; ', $parts),
                'can_retry' => true,
            ];
        }

        if ($cancelled = $tasks->firstWhere('status', PublicationTaskStatus::CANCELLED)) {
            return ['status' => self::STATUS_WARNING, 'tooltip' => $cancelled->error ?? 'Отменено', 'can_retry' => false];
        }

        if ($inProgress->isNotEmpty()) {
            return [
                'status' => self::STATUS_PROCESSING,
                'tooltip' => 'Задачи ещё выполняются',
                'can_retry' => false,
            ];
        }

        return [
            'status' => self::STATUS_WARNING,
            'tooltip' => 'Есть незавершённые задачи',
            'can_retry' => false,
        ];
    }
}
