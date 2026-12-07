<?php

declare(strict_types=1);

namespace App\Services\Posting;

use App\Jobs\SendOfferChannel;
use App\Models\OfferChannelRun;
use App\Scenarios\TaskDispatcher;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class PostingDispatch
{
    public function __construct(private TaskDispatcher $vkTasks) {}

    public function forOffer(int $offerId): void
    {
        OfferChannelRun::where('offer_id', $offerId)
            ->whereIn('state', ['vk_tasks', 'pending'])
            ->each(fn (OfferChannelRun $run) => $this->dispatch($run));
    }

    public function dispatch(OfferChannelRun $run): void
    {
        try {
            if ($run->state === 'vk_tasks' && $run->publication_id !== null) {
                $this->vkTasks->dispatch($run->publication_id);

                return;
            }

            DB::transaction(function () use ($run): void {
                $locked = OfferChannelRun::lockForUpdate()->findOrFail($run->id);
                if ($locked->state !== 'pending' || $locked->enqueued_at?->gt(now()->subMinutes(15))) {
                    return;
                }

                $locked->update(['enqueued_at' => now()]);
                $job = config("posting.channels.{$locked->channel}.job", SendOfferChannel::class);
                Bus::dispatch((new $job($locked->id))->beforeCommit());
            });
        } catch (Throwable $e) {
            Log::channel('job')->warning('Постановка публикации в очередь отложена', ['run_id' => $run->id]);
            Log::channel(config("posting.channels.{$run->channel}.log_channel", 'posting'))->error('Постановка публикации в очередь отложена', ['run_id' => $run->id, 'error_type' => $e::class]);
        }
    }
}
