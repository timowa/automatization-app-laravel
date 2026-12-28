<?php

declare(strict_types=1);

namespace App\Services\Ok;

use App\DTO\OfferChanged;
use App\DTO\PublicationAction;
use App\DTO\ScenarioHistory;
use App\Enums\Deal;
use App\Enums\PublicationTaskType as Task;
use App\Enums\ScenarioType;
use App\Models\Offer;
use App\Scenarios\ScenarioResolver;
use App\Services\Posting\PublicationHistory;
use App\Services\Posting\ScenarioPlanner;

final class OkPublicationPlanner extends ScenarioPlanner
{
    public function __construct(
        ScenarioResolver $resolver,
        PublicationHistory $history,
        private readonly OkGroupTargets $targets,
    ) {
        parent::__construct($resolver, $history);
    }

    protected function historyFor(OfferChanged $change): ScenarioHistory
    {
        $prior = $this->history->successful($change->current, 'ok')->distinct()->pluck('scenario');

        return new ScenarioHistory(
            $prior->all(),
            $prior->isEmpty() && $change->current->deal() === Deal::SALE,
            ! $prior->containsStrict(ScenarioType::SALE) && ! $prior->containsStrict(ScenarioType::RENT),
            $this->history->firstArchive($change->current),
        );
    }

    protected function actions(Offer $offer, ScenarioType $scenario, bool $internalOnly): array
    {
        if ($internalOnly) {
            return [];
        }

        $publish = ! in_array($scenario, [ScenarioType::WITHDRAWN, ScenarioType::DELAYED, ScenarioType::DELETED], true);
        $listing = in_array($scenario, [ScenarioType::SALE, ScenarioType::RENT, ScenarioType::PRICE_CHANGED, ScenarioType::AGENT_CHANGED], true);
        $actions = [];
        if ($publish) {
            $actions[] = new PublicationAction('post', Task::OK_POST, operation: 'post', destination: 'profile');
            if ($offer->images()->exists()) {
                $actions[] = new PublicationAction('moment', Task::OK_MOMENT, 'post', 'moment', 'profile');
            }
        }
        foreach ($this->targets->groups($offer) as $group) {
            if ($publish) {
                $actions[] = new PublicationAction("reshare-$group", Task::OK_REPOST, 'post', 'reshare', $group);
            }
            if ($listing) {
                $actions[] = new PublicationAction("product-$group", Task::OK_PRODUCT, "reshare-$group", 'product', $group);
            } elseif ($scenario !== ScenarioType::ANNOUNCEMENT && $this->targets->productId($offer, $group) !== null) {
                $actions[] = new PublicationAction("close-$group", Task::OK_CLOSE_PRODUCT, operation: 'close', destination: $group);
            }
        }

        return $actions;
    }
}
