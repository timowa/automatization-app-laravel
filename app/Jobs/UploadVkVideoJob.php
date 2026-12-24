<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Vk\Video\ProcessVkVideo;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use RuntimeException;
use Throwable;

final class UploadVkVideoJob implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public int $tries = 1;

    public int $timeout = 150;

    public function __construct(private readonly int $uploadId)
    {
        $this->onConnection('vk-video')->onQueue('vk-video')->afterCommit();
    }

    public function handle(ProcessVkVideo $processor): void
    {
        try {
            $processor->execute($this->uploadId);
        } catch (Throwable) {
            throw new RuntimeException('vk_video_worker_failed');
        }
    }
}
