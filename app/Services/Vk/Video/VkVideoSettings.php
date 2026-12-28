<?php

declare(strict_types=1);

namespace App\Services\Vk\Video;

use Illuminate\Support\Facades\DB;

final class VkVideoSettings
{
    /** @return array{upload_enabled: bool, delete_on_archive: bool} */
    public function get(): array
    {
        $settings = DB::table('vk_video_settings')->find(1);

        return [
            'upload_enabled' => (bool) ($settings->upload_enabled ?? false),
            'delete_on_archive' => (bool) ($settings->delete_on_archive ?? false),
        ];
    }

    public function save(bool $uploadEnabled, bool $deleteOnArchive): void
    {
        DB::table('vk_video_settings')->upsert([[
            'id' => 1,
            'upload_enabled' => $uploadEnabled,
            'attach_to_post' => false,
            'delete_on_archive' => $deleteOnArchive,
        ]], ['id'], ['upload_enabled', 'attach_to_post', 'delete_on_archive']);
    }
}
