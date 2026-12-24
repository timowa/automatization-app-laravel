<?php

declare(strict_types=1);

namespace App\Console\Commands;

use FilesystemIterator;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

final class PruneVkVideoPartsCommand extends Command
{
    protected $signature = 'vk:prune-video-parts';

    protected $description = 'Удалить незавершённые фрагменты скачивания видеозаписей после аварий';

    public function handle(): int
    {
        $directory = config('vk-video.directory');
        if (! is_dir($directory)) {
            return self::SUCCESS;
        }
        $lock = Cache::lock('vk:video:disk', 150);
        if (! $lock->get()) {
            return self::SUCCESS;
        }

        try {
            foreach (new FilesystemIterator($directory) as $entry) {
                if ($entry->isFile() && ! $entry->isLink()
                    && preg_match('/\A[0-9a-f]{32}\.[0-9a-f-]{36}\.part\z/', $entry->getFilename())
                    && $entry->getMTime() < now()->subDay()->timestamp) {
                    @unlink($entry->getPathname());
                }
            }
        } finally {
            $lock->release();
        }

        return self::SUCCESS;
    }
}
