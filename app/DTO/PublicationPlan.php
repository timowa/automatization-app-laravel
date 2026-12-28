<?php

declare(strict_types=1);

namespace App\DTO;

use App\Enums\ScenarioType;
use InvalidArgumentException;

final readonly class PublicationPlan
{
    /** @param list<PublicationAction> $actions Родитель всегда идёт до зависимого действия. */
    public function __construct(public ScenarioType $scenario, public array $actions)
    {
        $seen = [];
        foreach ($actions as $action) {
            if ($action->key === '' || isset($seen[$action->key])
                || ($action->parent !== null && ! isset($seen[$action->parent]))) {
                throw new InvalidArgumentException('Некорректный ключ или зависимость действия публикации.');
            }
            $seen[$action->key] = true;
        }
    }
}
