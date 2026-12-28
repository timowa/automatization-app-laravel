<?php

declare(strict_types=1);

namespace App\DTO;

use App\Enums\Category;
use App\Enums\City;
use App\Enums\Deal;
use App\Enums\OfferStatus;

final readonly class OfferData
{
    public function __construct(
        public ?int $offerId,
        public string $code,
        public ?int $stage,
        public ?OfferStatus $status,
        public ?City $city,
        public ?int $agentId,
        public ?int $price,
        public ?int $commission,
        public ?int $deposit,
        public ?float $area,
        public ?float $kitchenArea,
        public ?float $livingArea,
        public ?int $rooms,
        public ?int $roomsOffered,
        public ?int $floor,
        public ?int $floors,
        public array $imageUrls,
        public ?Deal $deal,
        public ?Category $category,
        public ?array $location,
        public ?string $skipReason = null,
        public ?array $payload = null,
        public array $videoUrls = [],
        public array $photos = [],
        public array $videoSources = [],
    ) {
    }

    public function getArray(): array
    {
        return [
            'offer_id' => $this->offerId,
            'code' => $this->code,
            'stage' => $this->stage,
            'status' => $this->status?->value,
            'city' => $this->city?->value,
            'agent_id' => $this->agentId,
            'price' => $this->price,
            'commission' => $this->commission,
            'deposit' => $this->deposit,
            'area' => $this->area,
            'kitchen_area' => $this->kitchenArea,
            'living_area' => $this->livingArea,
            'rooms' => $this->rooms,
            'rooms_offered' => $this->roomsOffered,
            'floor' => $this->floor,
            'floors_total' => $this->floors,
            'deal' => $this->deal?->value,
            'category' => $this->category?->value,
            'location' => $this->location,
            'skip_reason' => $this->skipReason,
            'payload' => $this->payload ?? ($this->videoUrls ? ['videos' => $this->videoUrls] : null),
        ];
    }
}
