<?php

namespace App\Scenarios;

use App\DTO\OfferChanged;
use App\DTO\ScenarioHistory;

abstract class ScenarioRule
{
    abstract public function passes(OfferChanged $offerChanged, ScenarioHistory $history): bool;
}
