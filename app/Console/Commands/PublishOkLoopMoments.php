<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\OfferStatus;
use App\Enums\ScenarioType;
use App\Models\Offer;
use App\Models\OfferChannelRun;
use App\Services\Ok\OkProfilePublisher;
use App\Services\Posting\ChannelRegistry;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class PublishOkLoopMoments extends Command
{
    protected $signature = 'ok:publish-loop-moments';
    protected $description = 'Повторяет активные Моменты ОК через три дня';

    public function handle(ChannelRegistry $channels, OkProfilePublisher $publisher): int
    {
        $failed = false;
        $runs = OfferChannelRun::where('channel', 'ok')->whereIn('scenario', [
            ScenarioType::SALE->value, ScenarioType::RENT->value,
            ScenarioType::PRICE_CHANGED->value, ScenarioType::AGENT_CHANGED->value,
        ])->whereNotNull('results->moment')->where('created_at', '<=', now()->subDays(3));

        foreach ($runs->lazyById() as $candidate) {
            try {
                DB::transaction(function () use ($candidate, $channels, $publisher) {
                    $run = OfferChannelRun::lockForUpdate()->find($candidate->id);
                    $offer = $run?->offer;
                    if (! $offer || $channels->unavailableReason('ok', $offer->agent) !== null) {
                        return;
                    }
                    $later = Offer::where('code', $offer->code)->where('id', '>', $offer->id);
                    if ((clone $later)->where(function ($query) use ($offer) {
                        $query->where('status', '!=', OfferStatus::ACTIVE->value)
                            ->orWhere('agent_id', '!=', $offer->agent_id)
                            ->orWhereHas('channelRuns', fn ($runs) => $runs->where('channel', 'ok')->whereNotNull('results->post'));
                    })->exists()) {
                        return;
                    }
                    $results = $run->results;
                    $last = isset($results['moment_repeated_at'])
                        ? \Illuminate\Support\Carbon::parse($results['moment_repeated_at'])
                        : $run->created_at;
                    if ($last->copy()->addDays(3)->isFuture()) {
                        return;
                    }
                    $key = "ok-loop:{$run->id}:{$last->timestamp}";
                    $results['repeated_moment'] = $publisher->moment($offer, $offer->agent->okAccount, $key, $results['post']);
                    $results['moment_repeated_at'] = now()->toIso8601String();
                    $run->update(['results' => $results]);
                });
            } catch (Throwable $error) {
                $failed = true;
                Log::channel('ok')->error('Не удалось повторить Момент', ['run_id' => $candidate->id, 'error_type' => $error::class]);
            }
        }
        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
