<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Vk\Video\AttachVkVideo;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;

final class AttachVkVideoJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 150;

    public function __construct(private readonly int $publicationId)
    {
        $this->onConnection('vk-video')->onQueue('vk-video')->afterCommit();
    }

    public function handle(AttachVkVideo $attachment): void
    {
        $attachment->execute($this->publicationId);
    }
}
