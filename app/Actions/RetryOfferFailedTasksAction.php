<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\PublicationTaskStatus;
use App\Enums\PublicationTaskType;
use App\Services\Vk\Video\RegisterVkVideoSources;
use App\Helpers\JobResolver;
use App\Models\Offer;
use App\Models\Publication;
use App\Models\PublicationTask;
use App\Scenarios\TaskDispatcher;
use App\Services\OfferHealthStatusResolver;
use App\Services\Posting\PostingTaskGate;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class RetryOfferFailedTasksAction
{
    public function __construct(
        private readonly JobResolver $jobResolver,
        private readonly OfferHealthStatusResolver $healthStatusResolver,
        private readonly PostingTaskGate $gate,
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
            $retried += DB::transaction(function () use ($task, &$reason, &$videoPublications): int {
                $locked = PublicationTask::lockForUpdate()->findOrFail($task->id);
                if ($locked->status !== PublicationTaskStatus::FAILED) {
                    return 0;
                }

                $blocked = $this->gate->reason($locked, includeVideoOrder: false);
                if ($blocked !== null) {
                    $reason = $blocked;

                    return 0;
                }

                if ($locked->type->uploadsVideo()) {
                    if ($locked->type === PublicationTaskType::VK_UPLOAD_VIDEO) {
                        app(RegisterVkVideoSources::class)->resumeFailed((int) $locked->result['upload_id']);
                    }
                    $locked->update(['status' => PublicationTaskStatus::WAITING, 'error' => null]);
                    $videoPublications[$locked->publication_id] = $locked->publication_id;

                    return 1;
                }

                $locked->update(['status' => PublicationTaskStatus::QUEUED, 'error' => null]);
                $job = $this->jobResolver->resolve($locked->type);
                Bus::dispatch((new $job($locked->id))->beforeCommit());

                return 1;
            });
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
