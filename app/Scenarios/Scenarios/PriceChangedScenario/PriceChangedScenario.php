<?php

namespace App\Scenarios\Scenarios\PriceChangedScenario;

use App\Enums\ScenarioType;
use App\Scenarios\Rules\ActiveStatusRule;
use App\Scenarios\Rules\OfferHasPrice;
use App\Scenarios\Rules\PreviousPublicationRule;
use App\Scenarios\Rules\PriceDecreasedRule;
use App\Scenarios\Scenario;

class PriceChangedScenario extends Scenario
{
    public function type(): ScenarioType
    {
        return ScenarioType::PRICE_CHANGED;
    }

    public function rules(): array
    {
        return [
            PreviousPublicationRule::class,
            PriceDecreasedRule::class,
            ActiveStatusRule::class,
            OfferHasPrice::class,
        ];
    }
}
