<?php

namespace App\Scenarios\Scenarios\RentScenario;

use App\Enums\ScenarioType;
use App\Scenarios\Rules\ActiveStatusRule;
use App\Scenarios\Rules\DealIsRentOutRule;
use App\Scenarios\Rules\NewOfferOrAnnouncementRule;
use App\Scenarios\Rules\OfferHasPrice;
use App\Scenarios\Scenario;

class RentScenario extends Scenario
{
    public function type(): ScenarioType
    {
        return ScenarioType::RENT;
    }

    public function rules(): array
    {
        return [
            NewOfferOrAnnouncementRule::class,
            ActiveStatusRule::class,
            OfferHasPrice::class,
            DealIsRentOutRule::class,
        ];
    }
}
