<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\OfferStatus;
use App\Models\Offer;
use Illuminate\Database\Eloquent\Builder as OfferBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class OfferSnapshots
{
    /** Не заменяем статус объекта отклонённым запросом или копией старого снимка. */
    public static function accepted(): Builder
    {
        return DB::table('offers as snapshot')
            ->whereNotNull('snapshot.status')
            ->where(fn (Builder $query) => $query
                ->whereNull('snapshot.skip_reason')
                ->orWhereExists(fn (Builder $query) => $query->from('publications')
                    ->whereColumn('publications.offer_id', 'snapshot.id')));
    }

    /** @return OfferBuilder<Offer> */
    public static function forList(): OfferBuilder
    {
        $latest = self::accepted()->selectRaw('snapshot.code, MAX(snapshot.id) AS latest_id')
            ->groupBy('snapshot.code');

        return Offer::query()->select('offers.*')
            ->leftJoinSub($latest, 'latest', 'latest.code', '=', 'offers.code')
            ->leftJoin('offers as current_offer', 'current_offer.id', '=', 'latest.latest_id')
            ->addSelect('current_offer.is_draft as current_is_draft')
            ->selectRaw('COALESCE(current_offer.status, offers.status) AS current_status')
            ->selectRaw('latest.latest_id > offers.id AS has_newer_offer');
    }

    public static function hasNewer(Offer $offer): bool
    {
        return self::accepted()->where('snapshot.code', $offer->code)
            ->where('snapshot.id', '>', $offer->id)->exists();
    }

    public static function archivedSince(Offer $offer): bool
    {
        return $offer->status() === OfferStatus::ARCHIVE || self::accepted()
            ->where('snapshot.code', $offer->code)
            ->where('snapshot.id', '>', $offer->id)
            ->where('snapshot.status', OfferStatus::ARCHIVE->value)->exists();
    }

    public static function superseded(Offer $offer): bool
    {
        $latest = self::accepted()->where('snapshot.code', $offer->code)
            ->where('snapshot.id', '>', $offer->id)->latest('snapshot.id')
            ->first(['snapshot.agent_id', 'snapshot.status', 'snapshot.deal', 'snapshot.price']);

        return $latest !== null && ((int) $latest->agent_id !== (int) $offer->agent_id
            || (int) $latest->status !== (int) $offer->status
            || (int) $latest->deal !== (int) $offer->deal
            || (int) $latest->price !== (int) $offer->price);
    }
}
