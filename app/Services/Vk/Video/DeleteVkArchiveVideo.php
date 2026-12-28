<?php

declare(strict_types=1);

namespace App\Services\Vk\Video;

use App\Models\VkUser;
use Illuminate\Support\Facades\DB;

final class DeleteVkArchiveVideo
{
    public function __construct(private VkVideoTransport $transport) {}

    /** A null result means no video was created in VK. */
    public function execute(int $uploadId): ?string
    {
        return DB::transaction(function () use ($uploadId): ?string {
            $query = DB::table('vk_video_uploads')->where('id', $uploadId);
            $upload = $query->lockForUpdate()->first();
            if ($upload === null) {
                throw new VideoOperationFailed('video_record_missing');
            }

            $reference = $upload->video_id === null ? null : "video{$upload->owner_id}_{$upload->video_id}";
            if ($upload->deleted_at !== null) {
                return $reference;
            }

            if ($upload->lease_until !== null && $upload->lease_until > now()->toDateTimeString()) {
                throw new VideoOperationFailed('upload_in_progress', true);
            }

            if ($upload->video_id === null && in_array($upload->phase, ['reserving', 'review'], true)) {
                throw new VideoOperationFailed('video_id_unconfirmed');
            }
            if ($reference !== null) {
                $user = VkUser::where('agent_id', $upload->agent_id)
                    ->where('vk_user_id', $upload->owner_id)->first();
                if ($user === null || ! $user->is_token_available || $user->getToken() === '') {
                    throw new VideoOperationFailed('video_owner_unavailable');
                }

                $token = $user->getToken();
                $owner = (int) $upload->owner_id;
                $video = (int) $upload->video_id;
                $this->transport->checkAccess($token, $owner);
                $this->transport->delete($token, $owner, $video);
            }

            $query->update([
                'deleted_at' => now(),
                'canonical' => null,
                'phase' => $upload->file_key === null ? 'deleted' : 'cleanup',
                'next_at' => $upload->file_key === null ? null : now(),

                'lease_until' => null,
                'lease_token' => null,
                'upload_url' => null,
                'error_code' => null,
                'updated_at' => now(),
            ]);

            return $reference;
        });
    }
}
