<?php

namespace App\Scenarios;

use App\Enums\ScenarioType;

abstract class Scenario
{
    abstract public function type(): ScenarioType;

    abstract public function rules(): array;
}
