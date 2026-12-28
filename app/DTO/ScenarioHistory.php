<?php

declare(strict_types=1);

namespace App\DTO;

use App\Enums\ScenarioType;

final readonly class ScenarioHistory
{
    /** @param list<ScenarioType> $scenarios */
    public function __construct(
        public array $scenarios,
        public bool $canAnnounce,
        public bool $canStart,
        public bool $firstArchive,
    ) {}

    public function contains(?ScenarioType $scenario = null): bool
    {
        return $scenario === null ? $this->scenarios !== [] : in_array($scenario, $this->scenarios, true);
    }
}
