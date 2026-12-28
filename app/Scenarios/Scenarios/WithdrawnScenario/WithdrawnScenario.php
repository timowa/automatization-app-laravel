<?php

namespace App\Scenarios\Scenarios\WithdrawnScenario;

use App\Enums\ScenarioType;
use App\Scenarios\Rules\RemovedStatusRule;
use App\Scenarios\Scenario;

class WithdrawnScenario extends Scenario
{
    public function type(): ScenarioType
    {
        return ScenarioType::WITHDRAWN;
    }

    public function rules(): array
    {
        return [
            RemovedStatusRule::class,
        ];
    }
}
