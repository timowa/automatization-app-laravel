<?php

namespace App\Scenarios\Rules;

use App\DTO\OfferChanged;
use App\DTO\ScenarioHistory;
use App\Enums\ScenarioType;
use App\Scenarios\ScenarioRule;

class PreviousPublicationRule extends ScenarioRule
{
    public function passes(OfferChanged $offerChanged, ScenarioHistory $history): bool
    {
        return $offerChanged->previous !== null && $history->contains($this->requiredScenario());
    }

    protected function requiredScenario(): ?ScenarioType
    {
        return null;
    }
}
