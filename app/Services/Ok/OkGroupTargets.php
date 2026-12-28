<?php

declare(strict_types=1);

namespace App\Services\Ok;

use App\Enums\PostingChannel;
use App\Models\Offer;
use App\Models\PublicationTask;
use App\Services\Posting\ChannelGroupDirectory;

final class OkGroupTargets
{
    public function __construct(private readonly ChannelGroupDirectory $directory) {}

    /** @return list<string> */
    public function groups(Offer $offer): array
    {
        return array_map('strval', $this->directory->idsFor(PostingChannel::OK, $offer->city()));
    }

    public function productId(Offer $offer, string $group): ?string
    {
        $task = PublicationTask::query()
            ->whereHas('publication', fn ($query) => $query->where('channel', 'ok')->where('offer_id', '<', $offer->id)
                ->whereHas('offer', fn ($offers) => $offers->where('code', $offer->code)->where('agent_id', $offer->agent_id)))
            ->where('destination', $group)->whereIn('operation', ['product', 'close'])
            ->where('status', 'success')->orderByDesc('id')->first();

        return $task?->operation === 'product' ? $task->external_id : null;
    }
}
