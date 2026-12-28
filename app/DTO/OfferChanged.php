<?php

namespace App\DTO;

use App\Models\Offer;

final readonly class OfferChanged
{
    public function __construct(
        public ?Offer $previous,
        public Offer $current,
        public array $changes,
    ) {}
}
