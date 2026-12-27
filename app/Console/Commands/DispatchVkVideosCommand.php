<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\AttachVkVideoJob;
use App\Jobs\UploadVkVideoJob;
use App\Services\Vk\Video\AttachVkVideo;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class DispatchVkVideosCommand extends Command
{
    protected $signature = 'vk:dispatch-videos';

    protected $description = 'Поставить в очередь очередной этап загрузки и очистки видеозаписей';

    public function handle(): int
    {
        $this->due()->select('id')->eachById(function (object $upload): void {
            $until = now()->addMinutes(15);
            if ($this->due()->where('id', $upload->id)->update(['queued_until' => $until]) !== 1) {
                return;
            }

            try {
                Bus::dispatch(new UploadVkVideoJob($upload->id));
            } catch (Throwable) {
                DB::table('vk_video_uploads')->where('id', $upload->id)->where('queued_until', $until)
                    ->update(['queued_until' => null]);
                Log::channel('vk-videos')->warning('Не удалось поставить обработку видеозаписи в очередь', [
                    'upload_id' => $upload->id,
                ]);
            }
        });

        if (config('vk-video.enabled')) {
            AttachVkVideo::ready()->where('selection.next_at', '<=', now())
                ->select('selection.publication_id')->distinct()->eachById(function (object $selection): void {
                    $id = (int) $selection->publication_id;
                    $queue = DB::table('vk_post_videos')->where('publication_id', $id);
                    $until = now()->addMinutes(15);
                    if ((clone $queue)->where('next_at', '<=', now())->update(['next_at' => $until]) !== 1) {
                        return;
                    }

                    try {
                        Bus::dispatch(new AttachVkVideoJob($id));
                    } catch (Throwable) {
                        $queue->where('next_at', $until)->update(['next_at' => now()]);
                        Log::channel('vk-videos')->warning('Не удалось поставить добавление видео к посту в очередь', [
                            'publication_id' => $id,
                        ]);
                    }
                }, 100, 'selection.publication_id', 'publication_id');
        }

        return self::SUCCESS;
    }

    private function due(): Builder
    {
        return DB::table('vk_video_uploads')->where('next_at', '<=', now())
            ->where(fn (Builder $query) => $query->whereNull('queued_until')->orWhere('queued_until', '<=', now()))
            ->where(fn (Builder $query) => $query->whereNull('lease_until')->orWhere('lease_until', '<=', now()))
            ->when(! config('vk-video.enabled'), fn (Builder $query) => $query->where('phase', 'cleanup'));
    }
}
