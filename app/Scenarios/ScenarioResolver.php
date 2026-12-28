<?php

declare(strict_types=1);

namespace App\Scenarios;

use App\DTO\OfferChanged;
use App\DTO\ScenarioHistory;

final class ScenarioResolver
{
    public function __construct(private readonly ScenarioFactory $factory) {}

    public function resolve(OfferChanged $change, ScenarioHistory $history): ?Scenario
    {
        foreach ($this->factory->list() as $class) {
            $scenario = new $class;
            foreach ($scenario->rules() as $rule) {
                if (! (new $rule)->passes($change, $history)) {
                    continue 2;
                }
            }

            return $scenario;
        }

        return null;
    }
}
