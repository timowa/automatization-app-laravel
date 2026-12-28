<?php

declare(strict_types=1);

namespace App\Services\Vk;

use App\DTO\OfferChanged;
use App\DTO\PublicationAction;
use App\DTO\ScenarioHistory;
use App\Enums\PublicationTaskType as Task;
use App\Enums\ScenarioType;
use App\Helpers\PublicationTaskDependenceInspector;
use App\Models\Offer;
use App\Scenarios\ScenarioResolver;
use App\Services\Posting\PublicationHistory;
use App\Services\Posting\ScenarioPlanner;
use App\Services\Vk\Video\PlanVkArchiveVideoDeletion;

final class VkPublicationPlanner extends ScenarioPlanner
{
    public function __construct(
        ScenarioResolver $resolver,
        PublicationHistory $history,
        private readonly PublicationTaskDependenceInspector $dependencies,
        private readonly PlanVkArchiveVideoDeletion $archiveVideos,
    ) {
        parent::__construct($resolver, $history);
    }

    protected function historyFor(OfferChanged $change): ScenarioHistory
    {
        $prior = $this->history->prior($change->current, 'vk')->pluck('scenario', 'offer_id');

        return new ScenarioHistory(
            $prior->values()->uniqueStrict()->all(),
            $change->previous === null,
            $change->previous === null || $prior->get($change->previous->id) === ScenarioType::ANNOUNCEMENT,
            $this->history->firstArchive($change->current),
        );
    }

    protected function actions(Offer $offer, ScenarioType $scenario, bool $internalOnly): array
    {
        $types = $this->types($scenario);
        if ($internalOnly) {
            $types = in_array(Task::VK_END_LOOP_STORY, $types, true) ? [Task::VK_END_LOOP_STORY] : [];
        } elseif (! empty($offer->payload['videos']) && ! $offer->images()->exists()) {
            $types = array_filter($types, static fn (Task $type): bool => ! in_array($type, [
                Task::VK_UPLOAD_IMAGES, Task::VK_STORY, Task::VK_LOOP_STORY, Task::VK_CREATE_PRODUCT,
            ], true));
        }

        $actions = [];
        foreach ($types as $type) {
            $parent = $this->dependencies->inspect($type);
            $actions[] = new PublicationAction($type->value, $type,
                in_array($parent, $types, true) ? $parent->value : null);
        }
        if (! $internalOnly) {
            array_push($actions, ...$this->archiveVideos->actions($offer));
        }
        if (in_array(Task::VK_POST, $types, true)) {
            $actions[] = new PublicationAction(Task::VK_CHECK_VIDEOS->value, Task::VK_CHECK_VIDEOS, Task::VK_POST->value);
        }

        return $actions;
    }

    /** @return list<Task> */
    private function types(ScenarioType $scenario): array
    {
        $post = [Task::VK_UPLOAD_IMAGES, Task::VK_POST];
        $listing = [...$post, Task::VK_REPOST, Task::VK_LOOP_STORY, Task::VK_COMMENT];
        $finish = [Task::VK_ARCHIVE_PRODUCT, Task::VK_END_LOOP_STORY];

        return match ($scenario) {
            ScenarioType::ANNOUNCEMENT => [...$post, Task::VK_STORY, Task::VK_REPOST],
            ScenarioType::SALE, ScenarioType::RENT => [...$listing, Task::VK_CREATE_PRODUCT],
            ScenarioType::PRICE_CHANGED, ScenarioType::AGENT_CHANGED => [...$listing, Task::VK_EDIT_PRODUCT],
            ScenarioType::BOOKING => [...$post, Task::VK_REPOST, Task::VK_STORY, ...$finish],
            ScenarioType::SOLD, ScenarioType::RENT_OUT, ScenarioType::FEEDBACK => [...$post, Task::VK_REPOST, ...$finish],
            ScenarioType::WITHDRAWN, ScenarioType::DELAYED, ScenarioType::DELETED => [Task::VK_END_LOOP_STORY, Task::VK_ARCHIVE_PRODUCT],
        };
    }
}
