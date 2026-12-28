<?php

declare(strict_types=1);

namespace App\Services\Posting;

use App\Enums\OfferStatus;
use App\Enums\PublicationTaskType;
use App\Models\Offer;
use App\Models\Publication;
use App\Services\OfferSnapshots;
use Illuminate\Database\Eloquent\Builder;

final class PublicationHistory
{
    public function prior(Offer $offer, string $channel): Builder
    {
        return Publication::query()->where('channel', $channel)
            ->where('offer_id', '<', $offer->id)->whereNotNull('scenario')
            ->whereRelation('offer', 'code', $offer->code);
    }

    public function successful(Offer $offer, string $channel): Builder
    {
        return $this->prior($offer, $channel)->where('state', 'tasks')
            ->whereHas('tasks')
            ->whereDoesntHave('tasks', function (Builder $tasks): void {
                $tasks->whereNotIn('type', [PublicationTaskType::OK_CHECK_VIDEOS, PublicationTaskType::OK_UPLOAD_VIDEO])
                    ->where('status', '!=', 'success');
            });
    }

    public function firstArchive(Offer $offer): bool
    {
        return $offer->status() === OfferStatus::ARCHIVE && ! OfferSnapshots::accepted()
            ->where('snapshot.code', $offer->code)->where('snapshot.id', '<', $offer->id)
            ->where('snapshot.status', OfferStatus::ARCHIVE->value)->exists();
    }
}
