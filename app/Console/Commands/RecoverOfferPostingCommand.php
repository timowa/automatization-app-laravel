<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\PublicationTaskStatus;
use App\Events\OfferCreatedEvent;
use App\Models\Offer;
use App\Models\OfferChannelRun;
use App\Services\Posting\PlanOfferChannels;
use App\Services\Posting\PostingDispatch;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class RecoverOfferPostingCommand extends Command
{
    protected $signature = 'posting:recover';

    protected $description = 'Возобновить обработку офферов и постановку публикаций в очередь';

    public function handle(PlanOfferChannels $planner, PostingDispatch $dispatch): int
    {
        Offer::where('posting_pending', true)->eachById(function (Offer $offer) use ($planner): void {
            try {
                $planner->execute(new OfferCreatedEvent($offer->posting_previous_offer_id, $offer->id));
            } catch (Throwable $e) {
                Log::channel('job')->warning('Обработка оффера отложена', ['offer_id' => $offer->id]);
                Log::channel('posting')->error('Обработка оффера отложена', ['offer_id' => $offer->id, 'error_type' => $e::class]);
            }
        });

        OfferChannelRun::where(function ($query): void {
            $query->where(function ($pending): void {
                $pending->where('state', 'pending')->where(function ($lease): void {
                    $lease->whereNull('enqueued_at')->orWhere('enqueued_at', '<=', now()->subMinutes(15));
                });
            })->orWhere(function ($vk): void {
                $vk->where('state', 'vk_tasks')->whereExists(function ($tasks): void {
                    $tasks->selectRaw('1')->from('publication_tasks')
                        ->whereColumn('publication_tasks.publication_id', 'offer_channel_runs.publication_id')
                        ->where('status', PublicationTaskStatus::PENDING->value);
                });
            });
        })->eachById(fn (OfferChannelRun $run) => $dispatch->dispatch($run));

        return self::SUCCESS;
    }
}
