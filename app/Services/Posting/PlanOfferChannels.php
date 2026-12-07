<?php

declare(strict_types=1);

namespace App\Services\Posting;

use App\Actions\CreatePublicationAction;
use App\DTO\OfferChanged;
use App\Enums\PublicationTaskType;
use App\Events\OfferCreatedEvent;
use App\Helpers\OfferChangesDetector;
use App\Models\Offer;
use App\Models\OfferChannelRun;
use App\Scenarios\ScenarioResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class PlanOfferChannels
{
    public function __construct(
        private ChannelRegistry $channels,
        private OfferChangesDetector $changes,
        private ScenarioResolver $vkScenarios,
        private CreatePublicationAction $vkPublications,
    ) {}

    public function execute(OfferCreatedEvent $event): void
    {
        DB::transaction(function () use ($event): void {
            $offer = Offer::lockForUpdate()->findOrFail($event->newOfferId);
            if ($offer->skip_reason || (! $offer->posting_pending && $offer->channelRuns()->exists())) {
                return;
            }

            $previousId = $offer->posting_pending ? $offer->posting_previous_offer_id : $event->prevOfferId;
            $previous = $previousId ? Offer::find($previousId) : null;
            $change = new OfferChanged($previous, $offer, $this->changes->detect($previous, $offer));

            foreach (array_keys($this->channels->definitions()) as $channel) {
                if ($channel !== 'vk'
                    && ! $this->channels->connected($channel, $offer->agent)
                    && ! $this->channels->allowed($channel, $offer->agent)) {
                    continue;
                }

                $run = OfferChannelRun::firstOrCreate(
                    ['offer_id' => $offer->id, 'channel' => $channel],
                    ['state' => 'planning'],
                );
                if ($run->state !== 'planning') {
                    continue;
                }

                try {
                    DB::transaction(fn () => $this->plan($run, $change));
                } catch (Throwable $e) {
                    $run->refresh()->update(['state' => 'planning_failed', 'reason' => 'Не удалось подготовить публикацию']);
                    Log::channel('job')->warning('Ошибка подготовки публикации', ['run_id' => $run->id]);
                    Log::channel(config("posting.channels.{$run->channel}.log_channel", 'posting'))->error('Ошибка подготовки публикации', ['run_id' => $run->id, 'error_type' => $e::class]);
                }
            }

            $offer->forceFill(['posting_pending' => false])->save();
        }, 3);
    }

    private function plan(OfferChannelRun $run, OfferChanged $change): void
    {
        $offer = $change->current;
        $reason = $this->channels->unavailableReason($run->channel, $offer->agent);
        if ($run->channel === 'vk') {
            $publication = $offer->publication()->first();
            if ($publication !== null) {
                $run->update(['publication_id' => $publication->id, 'scenario' => $publication->scenario->value, 'state' => 'vk_tasks']);

                return;
            }

            $scenario = $this->vkScenarios->resolve($change);
            if ($scenario !== null && ($reason === null || in_array(PublicationTaskType::VK_END_LOOP_STORY, $scenario->tasks(), true))) {
                $publication = $this->vkPublications->create($offer, $scenario, internalOnly: $reason !== null);
                $run->update([
                    'publication_id' => $publication->id,
                    'scenario' => $scenario->type()->value,
                    'state' => 'vk_tasks',
                    'reason' => $reason,
                ]);
                Log::channel('job')->info('Публикация и задачи созданы', ['offer_id' => $offer->id, 'scenario' => $scenario->type()->value]);

                return;
            }
        } elseif ($reason === null) {
            $handler = $this->channels->handler($run->channel);
            $history = OfferChannelRun::query()
                ->where('channel', $run->channel)->where('state', 'success')
                ->whereRelation('offer', 'code', $offer->code)->where('offer_id', '<', $offer->id);
            $plan = $handler->plan($change, $history);
            if ($plan !== null) {
                $actions = [];
                foreach ($plan['actions'] as $action) {
                    $dependencies = $action['depends_on'] ?? [];
                    if ($handler->supports($action['operation']) && array_diff($dependencies, array_keys($actions)) === []) {
                        $actions[$action['id']] = $action;
                    }
                }
                if ($actions !== []) {
                    $run->update(['scenario' => $plan['scenario'], 'plan' => array_values($actions), 'state' => 'pending']);

                    return;
                }

                $reason = 'Нет доступных действий для публикации';
            }
        }

        $run->update(['state' => 'skipped', 'reason' => $reason ?? 'Сценарий не выбран']);
    }
}
