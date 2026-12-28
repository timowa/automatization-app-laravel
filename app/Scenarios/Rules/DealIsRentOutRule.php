<?php

namespace App\Scenarios\Rules;

use App\DTO\OfferChanged;
use App\DTO\ScenarioHistory;
use App\Enums\Deal;
use App\Scenarios\ScenarioRule;

class DealIsRentOutRule extends ScenarioRule
{
    public function passes(OfferChanged $offerChanged, ScenarioHistory $history): bool
    {
        return $offerChanged->current->deal() === Deal::RENT_OUT;
    }
}
