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

        foreach ($sources as $index => $source) {
            $identity = [
                'agent_id' => $offer->agent_id,
                'owner_id' => $owner,
                'offer_code' => $offer->code,
                'url_hash' => hash('sha256', $source['url']),
            ];
            $now = now();
            DB::table('vk_video_uploads')->upsert([$identity + [
                'source_url' => Crypt::encryptString($source['url']),
                'phase' => 'download',
                'next_at' => $now,
                'wait_until' => $now->copy()->addMinutes(10),
                'created_at' => $now,
                'updated_at' => $now,
            ]], array_keys($identity), ['url_hash']);

            $uploadId = DB::table('vk_video_uploads')->where($identity)->lockForUpdate()->value('id');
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
