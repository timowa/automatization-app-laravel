<?php

declare(strict_types=1);

namespace App\Services\Vk\Stories;

use App\Models\VkWallPost;
use App\Models\Offer;

class VkStoriesContextFactory
{
    public function getContext(int $postId): VkStoriesContext
    {
        $post = VkWallPost::findOrFail($postId);
        return $this->forOffer($post->offer, $post->getFullId());
    }

    public function forOffer(Offer $offer, string $postId): VkStoriesContext
    {
        $agent = $offer->agent;

        return new VkStoriesContext(
            agentName: $agent->name,
            price: $offer->getPrice(),
            commission: $offer->commission,
            deposit: $offer->deposit,
            address: $offer->getAddressFromLocation(),
            rooms: (int) $offer->rooms,
            image: $offer->images->first()?->original_url ?? '',
            deal: $offer->deal() ?? \App\Enums\Deal::SALE,
            category: $offer->category() ?? \App\Enums\Category::APARTMENT,
            postId: $postId,
            offerId: (int) $offer->id,
        );
    }
}
