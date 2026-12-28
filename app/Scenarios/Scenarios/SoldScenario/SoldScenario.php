<?php

namespace App\Scenarios\Scenarios\SoldScenario;

use App\Enums\ScenarioType;
use App\Scenarios\Rules\ArchiveStatusRule;
use App\Scenarios\Rules\FirstArchiveRecordRule;
use App\Scenarios\Rules\PreviousSalePublicationRule;
use App\Scenarios\Scenario;

class SoldScenario extends Scenario
{
    public function type(): ScenarioType
    {
        return ScenarioType::SOLD;
    }

    public function rules(): array
    {
        return [
            PreviousSalePublicationRule::class,
            ArchiveStatusRule::class,
            FirstArchiveRecordRule::class,
        ];
    }
}
