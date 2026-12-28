<?php

namespace App\Scenarios\Rules;

use App\DTO\OfferChanged;
use App\DTO\ScenarioHistory;
use App\Scenarios\ScenarioRule;

class AgentChangedRule extends ScenarioRule
{
    public function passes(OfferChanged $offerChanged, ScenarioHistory $history): bool
    {
        return in_array('agent_id', $offerChanged->changes, true);
    }
}
