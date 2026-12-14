<?php

declare(strict_types=1);

namespace App\Services\Posting;

use App\Models\Agent;
use Illuminate\Support\Facades\DB;

final class ChannelRegistry
{
    public function definitions(): array
    {
        return config('posting.channels', []);
    }

    public function handler(string $channel): ?ChannelHandler
    {
        $handler = $this->definitions()[$channel]['handler'] ?? null;

        return $handler === null ? null : app($handler);
    }

    public function connected(string $channel, ?Agent $agent): bool
    {
        if ($agent === null) {
            return false;
        }

        return match ($channel) {
            'vk' => $agent->vkUser()->exists(),
            'ok' => $agent->okAccount()->exists(),
            default => $this->handler($channel)?->connected($agent) ?? false,
        };
    }

    public function allowed(string $channel, ?Agent $agent): bool
    {
        $definition = $this->definitions()[$channel] ?? [];

        return $agent !== null && (bool) (DB::table('agent_posting_channels')
            ->where('agent_id', $agent->id)->where('channel', $channel)->value('enabled')
            ?? $definition['default'] ?? false);
    }

    public function savePermissions(Agent $agent, array $permissions): void
    {
        $rows = [];
        foreach ($permissions as $channel => $enabled) {
            $rows[] = ['agent_id' => $agent->id, 'channel' => $channel, 'enabled' => (bool) $enabled];
        }

        if ($rows !== []) {
            DB::table('agent_posting_channels')->upsert($rows, ['agent_id', 'channel'], ['enabled']);
        }
    }

    public function disabledReason(string $channel, ?Agent $agent): ?string
    {
        if (! ($this->definitions()[$channel]['enabled'] ?? false)) {
            return 'Автопубликация выключена для канала';
        }

        return $this->allowed($channel, $agent) ? null : 'Автопубликация выключена для агента';
    }

    public function unavailableReason(string $channel, ?Agent $agent): ?string
    {
        if (! $this->connected($channel, $agent)) {
            return 'Аккаунт не подключён';
        }

        if ($channel !== 'vk' && $this->handler($channel) === null) {
            return 'Публикация пока недоступна';
        }

        return $this->disabledReason($channel, $agent);
    }
}
