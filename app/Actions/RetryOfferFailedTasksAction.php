<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\PublicationTaskStatus;
use App\Models\Offer;
use App\Models\Publication;
use App\Models\PublicationTask;
use App\Scenarios\TaskDispatcher;
use App\Services\OfferHealthStatusResolver;
use DomainException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class RetryOfferFailedTasksAction
{
    public function __construct(
        private readonly RetryPublicationTask $retry,
        private readonly OfferHealthStatusResolver $healthStatusResolver,
        private readonly TaskDispatcher $dispatcher,
    ) {}

    public function retryPreparation(Publication $publication): void
    {
        DB::transaction(function () use ($publication): void {
            $offer = Offer::lockForUpdate()->findOrFail($publication->offer_id);
            $updated = Publication::whereKey($publication->id)->where('state', 'planning_failed')
                ->update(['state' => 'planning', 'reason' => null]);
            if ($updated) {
                $offer->forceFill(['posting_pending' => true])->save();
            }
        });
    }

    /**
     * @return array{status: string, tooltip: string, can_retry: bool, retried: int}
     */
    public function execute(Offer $offer, ?string $channel = null): array
    {
        $offer->load(['publications.tasks']);

        $failedTasks = $offer->publications
            ->filter(fn ($publication) => $channel === null || $publication->channel === $channel)
            ->flatMap(fn ($publication) => $publication->tasks)
            ->filter(fn (PublicationTask $task): bool => $task->status === PublicationTaskStatus::FAILED);

        if ($failedTasks->isEmpty()) {
            throw new RuntimeException('Нет задач с ошибкой');
        }

        $retried = 0;
        $reason = null;
        $videoPublications = [];
        foreach ($failedTasks as $task) {
            try {
                $scheduled = $this->retry->execute($task->id, batch: true);
            } catch (DomainException $error) {
                $reason = $error->getMessage();

                continue;
            }
            if ($scheduled !== null) {
                $retried++;
                if ($scheduled->type->uploadsVideo()) {
                    $videoPublications[$scheduled->publication_id] = $scheduled->publication_id;
                }
            }
        }
        foreach ($videoPublications as $publicationId) {
            $this->dispatcher->dispatch($publicationId);
        }
        if ($retried === 0) {
            throw new RuntimeException($reason ?? 'Нет задач с ошибкой');
        }

        $offer->refresh()->load(['publications.tasks']);
        $health = $this->healthStatusResolver->resolve($offer);

        return [
            ...$health,
            'retried' => $retried,
        ];
    }
}
