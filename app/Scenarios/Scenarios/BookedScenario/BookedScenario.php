<?php

namespace App\Scenarios\Scenarios\BookedScenario;

use App\Enums\ScenarioType;
use App\Scenarios\Rules\BookedStatusRule;
use App\Scenarios\Rules\PreviousPublicationRule;
use App\Scenarios\Scenario;

class BookedScenario extends Scenario
{
    public function type(): ScenarioType
    {
        return ScenarioType::BOOKING;
    }

    public function rules(): array
    {
        return [
            PreviousPublicationRule::class,
            BookedStatusRule::class,
        ];
    }
}
