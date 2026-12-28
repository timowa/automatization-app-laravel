<?php

namespace App\Scenarios\Rules;

use App\DTO\OfferChanged;
use App\DTO\ScenarioHistory;
use App\Enums\OfferStatus;
use App\Scenarios\ScenarioRule;

class NewOfferRule extends ScenarioRule
{
    public function passes(OfferChanged $offerChanged, ScenarioHistory $history): bool
    {
        return $history->canAnnounce && $offerChanged->current->status() === OfferStatus::ACTIVE;
    }
}
