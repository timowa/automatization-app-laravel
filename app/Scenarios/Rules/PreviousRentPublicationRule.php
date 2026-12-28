<?php

namespace App\Scenarios\Rules;

use App\Enums\ScenarioType;

final class PreviousRentPublicationRule extends PreviousPublicationRule
{
    protected function requiredScenario(): ScenarioType
    {
        return ScenarioType::RENT;
    }
}
