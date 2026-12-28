<?php

declare(strict_types=1);

namespace App\DTO;

use App\Enums\PublicationTaskType;

final readonly class PublicationAction
{
    public function __construct(
        public string $key,
        public PublicationTaskType $type,
        public ?string $parent = null,
        public ?string $operation = null,
        public ?string $destination = null,
    ) {}
}
