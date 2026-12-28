<?php

namespace App\Scenarios\Scenarios\SaleScenario;

use App\Enums\ScenarioType;
use App\Scenarios\Rules\ActiveStatusRule;
use App\Scenarios\Rules\DealIsSaleRule;
use App\Scenarios\Rules\NewOfferOrAnnouncementRule;
use App\Scenarios\Rules\OfferHasPrice;
use App\Scenarios\Scenario;

class SaleScenario extends Scenario
{
    public function type(): ScenarioType
    {
        return ScenarioType::SALE;
    }

    public function rules(): array
    {
        return [
            NewOfferOrAnnouncementRule::class,
            ActiveStatusRule::class,
            OfferHasPrice::class,
            DealIsSaleRule::class,
        ];
    }
}
