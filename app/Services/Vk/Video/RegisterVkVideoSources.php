<?php

declare(strict_types=1);

namespace App\Services\Vk\Video;

use App\Enums\OfferStatus;
use App\Models\Offer;
use App\Models\Publication;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final class RegisterVkVideoSources
{
    /** @return array<int, int> Индексы источников и номера загрузок. */
    public function record(Offer $offer, Publication $publication): array
    {
        $sources = $offer->payload['video_sources'] ?? [];
        $settings = app(VkVideoSettings::class)->get();
        if (! $settings['upload_enabled']
            || ($offer->status() === OfferStatus::ARCHIVE && $settings['delete_on_archive'])) {
            return [];
        }

        $user = $offer->agent?->vkUser;
        $owner = (int) $user?->vk_user_id;
        if ($owner <= 0 || ! $user->is_token_available || $user->getToken() === '') {
            return [];
        }

        // Different offers can list the same links in a different order.
        // Take their database locks in the same order while retaining each original occurrence.
        $hashes = array_map(fn (array $source): string => hash('sha256', $source['url']), $sources);
        asort($hashes, SORT_STRING);
        $uploads = [];
        foreach ($hashes as $index => $hash) {
            $source = $sources[$index];
            $identity = [
                'agent_id' => $offer->agent_id,
                'owner_id' => $owner,
                'url_hash' => $hash,
                'canonical' => true,
            ];
            $now = now();
            DB::table('vk_video_uploads')->upsert([$identity + [
                'offer_code' => $offer->code,
                'source_url' => Crypt::encryptString($source['url']),
                'phase' => 'download',
                'next_at' => $now,
                'wait_until' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]], array_keys($identity), ['url_hash']);

            $upload = DB::table('vk_video_uploads')->where($identity)->lockForUpdate()->sole(['id', 'video_id']);
            $uploadId = (int) $upload->id;
            $this->resumeFailed($uploadId);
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
            $uploads[$index] = $uploadId;
        }

        return $uploads;
    }

    /** Повтор допустим только до первой возможной отправки в ВК. */
    public function resumeFailed(int $uploadId): void
    {
        DB::table('vk_video_uploads')->where('id', $uploadId)
            ->whereIn('phase', ['cancelled', 'failed'])
            ->whereNull('deleted_at')->whereNull('video_id')->whereNull('confirm_until')
            ->whereNull('received_at')->whereNull('confirmed_at')->whereNull('lease_token')
            ->update([
                'phase' => 'download',
                'next_at' => now(),
                'attempts' => 0,
                'error_code' => null,
                'updated_at' => now(),
            ]);
    }
}
