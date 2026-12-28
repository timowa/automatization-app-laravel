<?php

declare(strict_types=1);

namespace App\Services\Posting;

use App\Actions\CreatePublicationAction;
use App\DTO\OfferChanged;
use App\Events\OfferCreatedEvent;
use App\Helpers\OfferChangesDetector;
use App\Models\Offer;
use App\Models\Publication;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class PlanOfferChannels
{
    public function __construct(
        private ChannelRegistry $channels,
        private OfferChangesDetector $changes,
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

            foreach ($this->channels->definitions() as $channel => $definition) {
                if (! ($definition['internal_actions'] ?? false)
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
        $internal = $this->channels->definitions()[$publication->channel]['internal_actions'] ?? false;
        $plan = $reason === null || $internal
            ? $this->channels->planner($publication->channel)->plan($change, internalOnly: $reason !== null)
            : null;

        if ($plan === null || $plan->actions === []) {
            $publication->update([
                'state' => 'skipped',
                'reason' => $reason ?? ($plan === null ? 'Сценарий не выбран' : 'Нет доступных действий для публикации'),
            ]);

            return;
        }

        $this->publications->execute($publication, $plan, $reason);
        Log::channel('job')->info(strtoupper($publication->channel).': Публикация и задачи созданы', [
            'offer_id' => $offer->id, 'scenario' => $plan->scenario->value,
        ]);
    }
}
