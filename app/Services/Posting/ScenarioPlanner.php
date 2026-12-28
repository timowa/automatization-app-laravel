<?php

declare(strict_types=1);

namespace App\Services\Posting;

use App\DTO\OfferChanged;
use App\DTO\PublicationAction;
use App\DTO\PublicationPlan;
use App\DTO\ScenarioHistory;
use App\Enums\ScenarioType;
use App\Models\Offer;
use App\Scenarios\ScenarioResolver;

abstract class ScenarioPlanner implements PublicationPlanner
{
    public function __construct(
        private readonly ScenarioResolver $resolver,
        protected readonly PublicationHistory $history,
    ) {}

    final public function plan(OfferChanged $change, bool $internalOnly): ?PublicationPlan
    {
        $scenario = $this->resolver->resolve($change, $this->historyFor($change))?->type();
        if ($scenario === null) {
            return null;
        }
        $actions = $this->actions($change->current, $scenario, $internalOnly);

        return $actions === [] ? null : new PublicationPlan($scenario, $actions);
    }

    abstract protected function historyFor(OfferChanged $change): ScenarioHistory;

    /** @return list<PublicationAction> */
    abstract protected function actions(Offer $offer, ScenarioType $scenario, bool $internalOnly): array;
}
