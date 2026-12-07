<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Agent;
use App\Models\Offer;
use App\Models\OfferChannelRun;
use App\Services\Posting\ChannelRegistry;
use App\Services\Posting\PostingDispatch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PostingChannelController extends Controller
{
    public function update(Request $request, Agent $agent, string $channel, ChannelRegistry $channels): JsonResponse|RedirectResponse
    {
        abort_unless(isset($channels->definitions()[$channel]), 404);
        $data = $request->validate(['enabled' => ['required', 'boolean']]);
        $channels->savePermissions($agent, [$channel => $data['enabled']]);

        $message = 'Настройка публикации сохранена';

        return $request->expectsJson()
            ? response()->json(['message' => $message])
            : back()->with('posting_status', $message);
    }

    public function retry(Offer $offer, string $channel, ChannelRegistry $channels, PostingDispatch $dispatch): RedirectResponse
    {
        $run = $offer->channelRuns()->where('channel', $channel)->firstOrFail();
        $reason = $channels->unavailableReason($channel, $offer->agent);
        if ($reason !== null) {
            return back()->with('posting_status', $reason);
        }

        if ($run->state === 'planning_failed') {
            DB::transaction(function () use ($offer, $run): void {
                $locked = Offer::lockForUpdate()->findOrFail($offer->id);
                $updated = OfferChannelRun::whereKey($run->id)->where('state', 'planning_failed')
                    ->update(['state' => 'planning', 'reason' => null]);
                if ($updated) {
                    $locked->forceFill(['posting_pending' => true])->save();
                }
            });

            return back()->with('posting_status', 'Повтор подготовки публикации запланирован');
        }

        abort_if($channel === 'vk', 404);
        $updated = OfferChannelRun::whereKey($run->id)->where('state', 'failed')
            ->update(['state' => 'pending', 'reason' => null, 'enqueued_at' => null]);
        if ($updated) {
            $dispatch->dispatch($run->refresh());
        }

        return back()->with('posting_status', $updated ? 'Повтор публикации запущен' : 'Нет ошибки отправки для повтора');
    }
}
