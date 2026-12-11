<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\RetryOfferFailedTasksAction;
use App\Models\Agent;
use App\Models\Offer;
use App\Services\Posting\ChannelRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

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

    public function retry(Offer $offer, string $channel, ChannelRegistry $channels, RetryOfferFailedTasksAction $retry): RedirectResponse
    {
        $publication = $offer->publications()->where('channel', $channel)->firstOrFail();
        $reason = $channels->unavailableReason($channel, $offer->agent);
        if ($reason !== null) {
            return back()->with('posting_status', $reason);
        }

        if ($publication->state === 'planning_failed') {
            $retry->retryPreparation($publication);

            return back()->with('posting_status', 'Повтор подготовки публикации запланирован');
        }

        try {
            $retry->execute($offer, $channel);

            return back()->with('posting_status', 'Повтор публикации запущен');
        } catch (\RuntimeException $error) {
            return back()->with('posting_status', $error->getMessage());
        }
    }
}
