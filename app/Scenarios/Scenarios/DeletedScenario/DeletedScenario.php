<?php

namespace App\Scenarios\Scenarios\DeletedScenario;

use App\Enums\ScenarioType;
use App\Scenarios\Rules\DeletedStatusRule;
use App\Scenarios\Scenario;

class DeletedScenario extends Scenario
{
    public function type(): ScenarioType
    {
        return ScenarioType::DELETED;
    }

    public function rules(): array
    {
        return [
            DeletedStatusRule::class,
        ];
    }
}
