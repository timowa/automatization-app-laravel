<?php

declare(strict_types=1);

namespace App\Services\Monitoring;

use App\Actions\ReceiveOfferWebhookAction;
use App\Models\Offer;
use App\Models\Publication;
use App\Models\PublicationTask;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Наблюдает только за зафиксированными изменениями, не подгружая связи. */
final class PublicationObserver implements ShouldHandleEventsAfterCommit
{
    public const OFFERS = 'monitoring.offers';

    public static function register(): void
    {
        Offer::observe(self::class);
        Publication::observe(self::class);
        PublicationTask::observe(self::class);
    }

    public function created(Offer|Publication|PublicationTask $model): void
    {
        try {
            if ($model instanceof Offer) {
                $request = request();
                if ($request->attributes->has(self::OFFERS)) {
                    $offers = $request->attributes->get(self::OFFERS);
                    $offers[] = [
                        'offer_id' => $model->id,
                        'result' => $model->is_draft ? 'draft' : match ($model->skip_reason) {
                            null => 'accepted',
                            ReceiveOfferWebhookAction::SKIP_REASON_DUPLICATE => 'duplicate',
                            default => 'skipped',
                        },
                    ];
                }
            } elseif ($model instanceof Publication) {
                Log::channel('monitoring')->info('Publication created', [
                    'event_name' => 'publication.created',
                    'offer_id' => $model->offer_id,
                    'publication_id' => $model->id,
                    'channel' => $model->channel,
                    'state' => $model->state,
                    'scenario' => $model->scenario?->value,
                ]);
            } else {
                $this->task($model);
            }
        } catch (Throwable) {
            // Отказ мониторинга не должен прерывать создание публикации.
        }
    }

    public function updated(Offer|Publication|PublicationTask $model): void
    {
        try {
            if ($model instanceof Offer && $model->wasChanged('skip_reason') && $model->skip_reason) {
                Log::channel('monitoring')->info('Offer skipped', [
                    'event_name' => 'offer.skipped',
                    'offer_id' => $model->id,
                    'result' => $model->skip_reason === 'Сценарий не выбран' ? 'no_scenario' : 'skipped',
                ]);
            } elseif ($model instanceof PublicationTask && $model->wasChanged('status')) {
                $this->task($model);
            }
        } catch (Throwable) {
            // Не меняем исход задания при ошибке журнала.
        }
    }

    private function task(PublicationTask $task): void
    {
        Log::channel('monitoring')->info('Publication task status', [
            'event_name' => 'publication.task',
            'publication_id' => $task->publication_id,
            'task_id' => $task->id,
            'type' => $task->type->value,
            'status' => $task->status->value,
            'attempt' => $task->result['attempt'] ?? null,
            'reason_code' => match ($task->status->value) {
                'cancelled' => 'superseded',
                'skipped' => 'not_required',
                'failed' => PublicationTask::hasUnconfirmedResult($task->result) ? 'unconfirmed' : 'failed',
                default => null,
            },
        ]);
    }
}
