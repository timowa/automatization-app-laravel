<?php

declare(strict_types=1);

namespace App\Services\Vk;

use Illuminate\Support\Facades\Storage;
use RuntimeException;

final class VkSharedLock
{
    public function run(string $key, callable $operation): mixed
    {
        $disk = Storage::disk('vk-loop-stories');
        $disk->makeDirectory('locks');
        $stream = @fopen($disk->path('locks/'.hash('sha256', $key).'.lock'), 'c+');
        if ($stream === false) {
            throw new RuntimeException('Общая блокировка ВКонтакте недоступна');
        }

        try {
            if (! flock($stream, LOCK_EX)) {
                throw new RuntimeException('Общая блокировка ВКонтакте недоступна');
            }

            return $operation($stream);
        } finally {
            fclose($stream);
        }
    }
}
