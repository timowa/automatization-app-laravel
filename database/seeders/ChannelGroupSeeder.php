<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

class ChannelGroupSeeder extends Seeder
{
    public function run(): void
    {
        $sql = File::get(database_path('seeders/prod.sql'));

        preg_match('/INSERT INTO `vk_groups` \([^)]+\) VALUES[\s\S]*?;/', $sql, $matches);
        if (! empty($matches[0])) {
            DB::unprepared(str_replace('`vk_groups`', '`channel_groups`', $matches[0]));
        }
    }
}
