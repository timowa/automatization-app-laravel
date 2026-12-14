<?php

declare(strict_types=1);

namespace App\Services\Posting;

use App\DTO\OfferChanged;
use App\Models\Agent;
use App\Models\Offer;
use Illuminate\Database\Eloquent\Builder;

interface ChannelHandler
{
    public function connected(Agent $agent): bool;

    public function supports(string $operation): bool;

    /**
     * History contains successful publications for the same object on this channel.
     *
     * @return array{scenario: string, actions: list<array{id: string, operation: string, destination: string, depends_on?: list<string>}>}|null
     */
    public function plan(OfferChanged $change, Builder $history): ?array;

    /**
     * Use the stable key to deduplicate retries. Media sources are in $offer->images.
     *
     * @param  array<string, string>  $dependencies  External IDs keyed by action ID.
     */
    public function send(Offer $offer, string $operation, string $destination, array $dependencies, string $key, string $scenario): string;
}
