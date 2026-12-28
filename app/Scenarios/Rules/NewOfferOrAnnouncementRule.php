<?php

namespace App\Scenarios\Rules;

use App\DTO\OfferChanged;
use App\DTO\ScenarioHistory;
use App\Scenarios\ScenarioRule;

class NewOfferOrAnnouncementRule extends ScenarioRule
{
    public function passes(OfferChanged $offerChanged, ScenarioHistory $history): bool
    {
        return $history->canStart;
    }
}
