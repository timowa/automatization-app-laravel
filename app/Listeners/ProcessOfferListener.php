<?php

namespace App\Listeners;

use App\Events\OfferCreatedEvent;
use App\Models\Publication;
use App\Scenarios\TaskDispatcher;
use App\Services\Posting\PlanOfferChannels;
use Illuminate\Contracts\Queue\ShouldQueue;

class ProcessOfferListener implements ShouldQueue
{
    public function __construct(
        private PlanOfferChannels $planner,
        private TaskDispatcher $dispatch,
    ) {}

    public function handle(OfferCreatedEvent $event): void
    {
        $this->planner->execute($event);
        Publication::where('offer_id', $event->newOfferId)->where('state', 'tasks')
            ->each(fn (Publication $publication) => $this->dispatch->dispatch($publication->id));
    }
}
