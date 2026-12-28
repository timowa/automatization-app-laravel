<?php

declare(strict_types=1);

namespace App\Services\Vk\Video;

use App\DTO\PublicationAction;
use App\Enums\OfferStatus;
use App\Enums\PublicationTaskType;
use App\Models\Offer;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class PlanVkArchiveVideoDeletion
{
    /** @return list<PublicationAction> */
    public function actions(Offer $offer): array
    {
        if ($offer->status() !== OfferStatus::ARCHIVE) {
            return [];
        }

        return DB::table('vk_video_uploads as upload')->whereNull('upload.deleted_at')
            ->where(fn (Builder $query) => $query->where('upload.offer_code', $offer->code)
                ->orWhereExists(fn (Builder $sources) => $sources->from('vk_video_sources as source')
                    ->join('offers as snapshot', 'snapshot.id', '=', 'source.offer_id')
                    ->whereColumn('source.upload_id', 'upload.id')
                    ->where('snapshot.code', $offer->code)->where('snapshot.id', '<=', $offer->id)))
            ->where(fn (Builder $query) => $query->whereNotNull('upload.video_id')
                ->orWhereNotNull('upload.next_at')->orWhereIn('upload.phase', ['reserving', 'review']))
            ->orderBy('upload.id')->get(['upload.id', 'upload.owner_id', 'upload.video_id'])
            ->map(static fn (object $upload): PublicationAction => new PublicationAction(
                PublicationTaskType::VK_DELETE_ARCHIVE_VIDEO->value.':'.$upload->id,
                PublicationTaskType::VK_DELETE_ARCHIVE_VIDEO,
                destination: $upload->video_id === null
                    ? 'Ролик №'.$upload->id
                    : "video{$upload->owner_id}_{$upload->video_id}",
            ))->all();
    }
}
