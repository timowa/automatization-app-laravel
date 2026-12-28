<?php

declare(strict_types=1);

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;

/** Previously queued attachments can finish without modifying a post. */
final class AttachVkVideoJob implements ShouldQueue
{
    use Queueable;

    public function __construct(private readonly int $publicationId) {}

    public function handle(): void {}
}
