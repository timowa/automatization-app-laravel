<?php

namespace App\Listeners;

use App\Events\OfferCreatedEvent;
use App\Services\Posting\PlanOfferChannels;
use App\Services\Posting\PostingDispatch;
use Illuminate\Contracts\Queue\ShouldQueue;

class ProcessOfferListener implements ShouldQueue
{
    public function __construct(
        private PlanOfferChannels $planner,
        private PostingDispatch $dispatch,
    ) {}

    public function handle(OfferCreatedEvent $event): void
    {
        $this->planner->execute($event);
        $this->dispatch->forOffer($event->newOfferId);
    }
}
