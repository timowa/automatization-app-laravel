<?php

namespace App\Scenarios\Scenarios\AgentChangedScenario;

use App\Enums\ScenarioType;
use App\Scenarios\Rules\ActiveStatusRule;
use App\Scenarios\Rules\AgentChangedRule;
use App\Scenarios\Rules\OfferHasPrice;
use App\Scenarios\Rules\PreviousPublicationRule;
use App\Scenarios\Scenario;

class AgentChangedScenario extends Scenario
{
    public function type(): ScenarioType
    {
        return ScenarioType::AGENT_CHANGED;
    }

    public function rules(): array
    {
        return [
            PreviousPublicationRule::class,
            AgentChangedRule::class,
            ActiveStatusRule::class,
            OfferHasPrice::class,
        ];
    }
}
