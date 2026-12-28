<?php

declare(strict_types=1);

namespace App\Services\Posting;

use App\DTO\OfferChanged;
use Illuminate\Database\Eloquent\Builder;

/** Каналы с собственными сценариями могут по-прежнему поставлять план вместе с отправителем. */
interface ChannelHandler extends ChannelSender
{
    /**
     * History contains successful publications for the same object on this channel.
     *
     * @return array{scenario: string, actions: list<array{id: string, operation: string, destination: string, depends_on?: list<string>}>}|null
     */
    public function plan(OfferChanged $change, Builder $history): ?array;
}
