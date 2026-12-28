<?php

declare(strict_types=1);

namespace App\Services\Posting;

use App\DTO\OfferChanged;
use App\DTO\PublicationAction;
use App\DTO\PublicationPlan;
use App\Enums\PublicationTaskType;
use App\Enums\ScenarioType;
use InvalidArgumentException;

/** Адаптер для подключаемых каналов с собственным форматом действий. */
final readonly class HandlerPlanner implements PublicationPlanner
{
    public function __construct(
        private string $channel,
        private ChannelHandler $handler,
        private PublicationHistory $history,
    ) {}

    public function plan(OfferChanged $change, bool $internalOnly): ?PublicationPlan
    {
        if ($internalOnly) {
            return null;
        }
        $plan = $this->handler->plan($change, $this->history->successful($change->current, $this->channel));
        if ($plan === null) {
            return null;
        }

        $actions = [];
        $unsupported = [];
        foreach ($plan['actions'] as $action) {
            $parents = $action['depends_on'] ?? [];
            if (count($parents) > 1) {
                throw new InvalidArgumentException('Допускается только одна зависимость задачи.');
            }
            if (! $this->handler->supports($action['operation']) || isset($unsupported[$parents[0] ?? ''])) {
                $unsupported[$action['id']] = true;

                continue;
            }
            $actions[] = new PublicationAction($action['id'], PublicationTaskType::CHANNEL_ACTION,
                $parents[0] ?? null, $action['operation'], $action['destination']);
        }

        return new PublicationPlan(ScenarioType::from($plan['scenario']), $actions);
    }
}
