<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Scenarios\TaskDispatcher;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;

/** Handles previously serialized jobs by handing off to publication tasks. */
final class UploadVkVideoJob implements ShouldQueue
{
    use Queueable;

    public function __construct(private readonly int $uploadId) {}

    public function handle(TaskDispatcher $dispatcher): void
    {
        $publications = DB::table('vk_video_sources')->where('upload_id', $this->uploadId)
            ->distinct()->pluck('publication_id');

        foreach ($publications as $publicationId) {
            $dispatcher->dispatch((int) $publicationId);
        }
    }
}
