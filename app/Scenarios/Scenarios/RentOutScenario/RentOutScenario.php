<?php

namespace App\Scenarios\Scenarios\RentOutScenario;

use App\Enums\ScenarioType;
use App\Scenarios\Rules\ArchiveStatusRule;
use App\Scenarios\Rules\FirstArchiveRecordRule;
use App\Scenarios\Rules\PreviousRentPublicationRule;
use App\Scenarios\Scenario;

class RentOutScenario extends Scenario
{
    public function type(): ScenarioType
    {
        return ScenarioType::RENT_OUT;
    }

    public function rules(): array
    {
        return [
            PreviousRentPublicationRule::class,
            ArchiveStatusRule::class,
            FirstArchiveRecordRule::class,
        ];
    }
}
