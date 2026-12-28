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

    public function planner(string $channel): PublicationPlanner
    {
        $planner = $this->definitions()[$channel]['planner'] ?? null;
        if ($planner !== null) {
            return app($planner);
        }
        $handler = $this->handler($channel);
        if (! $handler instanceof ChannelHandler) {
            throw new \LogicException('Для канала не настроено планирование.');
        }

        return new HandlerPlanner($channel, $handler, app(PublicationHistory::class));
    }

    public function handler(string $channel): ?ChannelSender
    {
        $handler = $this->definitions()[$channel]['handler'] ?? null;

        return $handler === null ? null : app($handler);
    }

    public function connected(string $channel, ?Agent $agent): bool
    {
        if ($agent === null) {
            return false;
        }

        $relation = $this->definitions()[$channel]['account_relation'] ?? null;

        return $relation === null
            ? ($this->handler($channel)?->connected($agent) ?? false)
            : $agent->{$relation}()->exists();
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

        if (! isset($this->definitions()[$channel]['planner']) && $this->handler($channel) === null) {
            return 'Публикация пока недоступна';
        }

        return $this->disabledReason($channel, $agent);
    }
}
