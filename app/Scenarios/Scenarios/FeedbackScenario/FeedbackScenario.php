<?php

namespace App\Scenarios\Scenarios\FeedbackScenario;

use App\Enums\ScenarioType;
use App\Scenarios\Rules\ArchiveStatusRule;
use App\Scenarios\Rules\PreviousPublicationRule;
use App\Scenarios\Scenario;

class FeedbackScenario extends Scenario
{
    public function type(): ScenarioType
    {
        return ScenarioType::FEEDBACK;
    }

    public function rules(): array
    {
        return [
            PreviousPublicationRule::class,
            ArchiveStatusRule::class,
        ];
    }
}
