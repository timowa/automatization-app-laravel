<?php

namespace App\Scenarios\Rules;

use App\Enums\ScenarioType;

final class PreviousSalePublicationRule extends PreviousPublicationRule
{
    protected function requiredScenario(): ScenarioType
    {
        return ScenarioType::SALE;
    }
}
