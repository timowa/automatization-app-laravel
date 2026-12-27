<?php

declare(strict_types=1);

namespace App\Services\Vk\Video;

use App\Enums\PublicationTaskType;
use App\Models\Offer;
use App\Models\Publication;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final class PlanVkVideos
{
    public function record(Offer $offer, Publication $publication): void
    {
        $sources = $offer->payload['video_sources'] ?? [];
        if (! config('vk-video.enabled') || $sources === []
            || ! $publication->tasks()->where('type', PublicationTaskType::VK_POST->value)->exists()) {
            return;
        }

        $user = $offer->agent?->vkUser;
        $owner = (int) $user?->vk_user_id;
        if ($owner <= 0 || ! $user->is_token_available || $user->getToken() === '') {
            return;
        }

        DB::table('vk_post_videos')->insertOrIgnore(['publication_id' => $publication->id, 'next_at' => now()]);

        // Different offers can list the same links in a different order.
        // Take their database locks in the same order while retaining each original occurrence.
        $hashes = array_map(fn (array $source): string => hash('sha256', $source['url']), $sources);
        asort($hashes, SORT_STRING);
        foreach ($hashes as $index => $hash) {
            $source = $sources[$index];
            $identity = [
                'agent_id' => $offer->agent_id,
                'url_hash' => $hash,
                'canonical' => true,
            ];
            $now = now();
            DB::table('vk_video_uploads')->upsert([$identity + [
                'owner_id' => $owner,
                'offer_code' => $offer->code,
                'source_url' => Crypt::encryptString($source['url']),
                'phase' => 'download',
                'next_at' => $now,
                'wait_until' => $now->copy()->addMinutes(10),
                'created_at' => $now,
                'updated_at' => $now,
            ]], array_keys($identity), ['url_hash']);

            $uploadId = DB::table('vk_video_uploads')->where($identity)->lockForUpdate()->value('id');
            DB::table('vk_video_uploads')->where('id', $uploadId)->where('phase', 'cancelled')
                ->whereNull('video_id')->update([
                    'owner_id' => $owner,
                    'phase' => 'download',
                    'next_at' => $now,
                    'wait_until' => $now->copy()->addMinutes(10),
                    'attempts' => 0,
                    'error_code' => null,
                ]);
            DB::table('vk_video_sources')->upsert([[
                'upload_id' => $uploadId,
                'offer_id' => $offer->id,
                'publication_id' => $publication->id,
                'occurrence' => $index,
                'field' => $source['field'],
                'source_index' => $source['index'],
                'link_key' => $source['key'],
                'title' => $source['title'],
            ]], ['offer_id', 'occurrence'], ['occurrence']);
            DB::table('vk_video_recipients')->insertOrIgnore(['upload_id' => $uploadId, 'channel' => 'vk']);
        }
    }
}
