<?php

declare(strict_types=1);

namespace App\Services\Posting;

use App\Models\Agent;
use App\Models\Offer;

interface ChannelSender
{
    public function connected(Agent $agent): bool;

    public function supports(string $operation): bool;

    /**
     * Use the stable key to deduplicate retries. Media sources are in $offer->images.
     *
     * @param  array<string, string>  $dependencies  External IDs keyed by action ID.
     */
    public function send(Offer $offer, string $operation, string $destination, array $dependencies, string $key, string $scenario): string;
}
