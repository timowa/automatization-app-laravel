<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\AgentVkFriendRequest;
use Illuminate\Support\Facades\DB;

final class GetMessageStatisticsAction
{
    /** @return list<array{date: string, birthday: int, welcome: int}> */
    public function execute(int $agentId): array
    {
        $today = today()->toImmutable();
        $start = $today->subDays(6);
        $range = [$start->toDateString(), $today->toDateString()];

        $birthdays = DB::table('agents_vk_friends')
            ->where('agent_id', $agentId)
            ->whereBetween('last_birthday_wish_at', $range)
            ->groupBy('last_birthday_wish_at')
            ->selectRaw('last_birthday_wish_at, COUNT(DISTINCT user_id) AS total')
            ->pluck('total', 'last_birthday_wish_at');

        $welcomes = DB::table('agent_vk_friend_requests')
            ->where('message_id', '>', AgentVkFriendRequest::AGENT_ALREADY_MESSAGED_SENTINEL)
            ->where('agent_id', $agentId)
            ->whereBetween('welcome_sent_on', $range)
            ->groupBy('welcome_sent_on')
            ->selectRaw('welcome_sent_on, COUNT(DISTINCT user_id) AS total')
            ->pluck('total', 'welcome_sent_on');

        $days = [];
        for ($day = $start; $day <= $today; $day = $day->addDay()) {
            $key = $day->toDateString();
            $days[] = [
                'date' => $day->format('d.m'),
                'birthday' => (int) $birthdays->get($key, 0),
                'welcome' => (int) $welcomes->get($key, 0),
            ];
        }

        return $days;
    }
}
