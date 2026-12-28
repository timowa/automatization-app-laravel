<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Events\OfferCreatedEvent;
use App\Helpers\PublicationTaskDependencyResolver;
use App\Models\Offer;
use App\Models\Publication;
use App\Scenarios\TaskDispatcher;
use App\Services\Posting\PlanOfferChannels;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class RecoverOfferPostingCommand extends Command
{
    protected $signature = 'posting:recover';

    protected $description = 'Возобновить обработку офферов и постановку публикаций в очередь';

    public function handle(PlanOfferChannels $planner, TaskDispatcher $dispatch, PublicationTaskDependencyResolver $dependencies): int
    {
        Offer::where('posting_pending', true)->where('is_draft', false)->eachById(function (Offer $offer) use ($planner): void {
            try {
                $planner->execute(new OfferCreatedEvent($offer->posting_previous_offer_id, $offer->id));
            } catch (Throwable $e) {
                Log::channel('job')->warning('APP: Обработка оффера отложена', ['offer_id' => $offer->id]);
                Log::channel('posting')->error('Обработка оффера отложена', ['offer_id' => $offer->id, 'error_type' => $e::class, 'exception' => $e]);
            }
        });
        Publication::where('state', 'tasks')
            ->whereHas('tasks', fn ($tasks) => $tasks->where('status', 'pending')
                ->orWhere(fn ($tasks) => $tasks->where('status', 'waiting')
                    ->whereHas('parentTask', fn ($parent) => $parent->where('status', 'success'))))
            ->eachById(function (Publication $publication) use ($dependencies, $dispatch): void {
                $dependencies->reconcile($publication->id);
                $dispatch->dispatch($publication->id);
            });

        return self::SUCCESS;
    }
}
