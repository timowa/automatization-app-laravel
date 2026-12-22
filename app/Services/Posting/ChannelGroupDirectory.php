<?php

declare(strict_types=1);

namespace App\Services\Posting;

use App\Enums\City;
use App\Enums\PostingChannel;
use App\Models\ChannelGroup;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ChannelGroupDirectory
{
    public function all(): Collection
    {
        return DB::table('channel_groups')->orderByDesc('id')->get();
    }

    /** @return list<array{id: int, name: string}> */
    public function vkGroups(): array
    {
        return DB::table('channel_groups')->where('channel', PostingChannel::VK->value)
            ->orderBy('city')->orderBy('group_id')->get(['group_id', 'city'])
            ->map(static fn (object $row): array => [
                'id' => (int) $row->group_id,
                'name' => City::tryFrom((int) $row->city)?->label() ?? 'Группа',
            ])->all();
    }

    public function hasGroups(PostingChannel $channel): bool
    {
        return DB::table('channel_groups')->where('channel', $channel->value)->exists();
    }

    /** @return list<int> */
    public function idsFor(PostingChannel $channel, ?City $city): array
    {
        if ($city === null) {
            return [];
        }

        return DB::table('channel_groups')
            ->where('channel', $channel->value)
            ->whereIn('city', array_column($city->acceptedGroupCities(), 'value'))
            ->orderBy('id')
            ->pluck('group_id')->map(static fn ($id): int => (int) $id)->all();
    }

    public function save(ChannelGroup $group, array $attributes): void
    {
        try {
            $group->fill($attributes)->save();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['group_id' => 'Такая группа уже есть на этой площадке.']);
        }
    }

    public function delete(ChannelGroup $group): void
    {
        $group->delete();
    }
}
