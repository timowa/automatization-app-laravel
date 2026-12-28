<?php

declare(strict_types=1);

namespace App\Services\Posting;

use App\Actions\CreatePublicationAction;
use App\DTO\OfferChanged;
use App\Enums\PublicationTaskType;
use App\Events\OfferCreatedEvent;
use App\Helpers\OfferChangesDetector;
use App\Models\Offer;
use App\Models\Publication;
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
        private CreatePublicationAction $publications,
    ) {}

    public function execute(OfferCreatedEvent $event): void
    {
        DB::transaction(function () use ($event): void {
            $offer = Offer::lockForUpdate()->findOrFail($event->newOfferId);
            if ($offer->is_draft || $offer->skip_reason || (! $offer->posting_pending && $offer->publications()->exists())) {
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

                $publication = Publication::firstOrCreate(
                    ['offer_id' => $offer->id, 'channel' => $channel],
                    ['state' => 'planning'],
                );
                if ($publication->state !== 'planning') {
                    continue;
                }

                try {
                    DB::transaction(fn () => $this->plan($publication, $change));
                } catch (Throwable $e) {
                    $publication->refresh()->update(['state' => 'planning_failed', 'reason' => 'Не удалось подготовить публикацию']);
                    Log::channel('job')->warning(strtoupper($channel).': Ошибка подготовки публикации', ['publication_id' => $publication->id]);
                    Log::channel(config("posting.channels.{$publication->channel}.log_channel", 'posting'))->error('Ошибка подготовки публикации', ['publication_id' => $publication->id, 'error_type' => $e::class, 'exception' => $e]);
                }
            }

            $offer->forceFill(['posting_pending' => false])->save();
        }, 3);
    }

    private function plan(Publication $publication, OfferChanged $change): void
    {
        $offer = $change->current;
        $reason = $this->channels->unavailableReason($publication->channel, $offer->agent);
        if ($publication->channel === 'vk') {
            $scenario = $this->vkScenarios->resolve($change);
            if ($scenario !== null && ($reason === null || in_array(PublicationTaskType::VK_END_LOOP_STORY, $scenario->tasks(), true))) {
                $this->publications->create($offer, $scenario, internalOnly: $reason !== null);
                $publication->update([
                    'scenario' => $scenario->type()->value,
                    'state' => 'tasks',
                    'reason' => $reason,
                ]);
                Log::channel('job')->info('VK: Публикация и задачи созданы', ['offer_id' => $offer->id, 'scenario' => $scenario->type()->value]);

                return;
            }
        } elseif ($reason === null) {
            $handler = $this->channels->handler($publication->channel);
            $history = Publication::query()
                ->where('channel', $publication->channel)->where('state', 'tasks')
                ->whereHas('tasks')->whereDoesntHave('tasks', fn ($tasks) => $tasks
                    ->whereNotIn('type', [PublicationTaskType::OK_CHECK_VIDEOS, PublicationTaskType::OK_UPLOAD_VIDEO])
                    ->where('status', '!=', 'success'))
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
                    $this->publications->createPlan($publication, array_values($actions));
                    $publication->update(['scenario' => $plan['scenario'], 'state' => 'tasks']);
                    Log::channel('job')->info(strtoupper($publication->channel).': Публикация и задачи созданы', [
                        'offer_id' => $offer->id,
                        'scenario' => $plan['scenario'],
                    ]);

                    return;
                }

                $reason = 'Нет доступных действий для публикации';
            }
        }

        $publication->update(['state' => 'skipped', 'reason' => $reason ?? 'Сценарий не выбран']);
    }
}
