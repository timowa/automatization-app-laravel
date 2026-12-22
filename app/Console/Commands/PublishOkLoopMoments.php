<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\OfferStatus;
use App\Enums\PublicationTaskStatus;
use App\Enums\ScenarioType;
use App\Models\Offer;
use App\Models\PublicationTask;
use App\Services\Ok\OkProfilePublisher;
use App\Services\Ok\OkPublicationAccess;
use App\Services\Posting\ChannelRegistry;
use App\Services\Posting\Recovery\RecoveryMedia;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class PublishOkLoopMoments extends Command
{
    protected $signature = 'ok:publish-loop-moments';

    protected $description = 'Повторяет активные Моменты ОК через три дня';

    public function handle(ChannelRegistry $channels, OkProfilePublisher $publisher): int
    {
        $failed = false;
        $tasks = PublicationTask::where('type', 'ok_moment')->where('status', 'success')
            ->whereHas('publication', fn ($query) => $query->where('channel', 'ok')->whereIn('scenario', [
                ScenarioType::SALE->value, ScenarioType::RENT->value,
                ScenarioType::PRICE_CHANGED->value, ScenarioType::AGENT_CHANGED->value,
            ]))->where('created_at', '<=', now()->subDays(3));

        foreach ($tasks->lazyById() as $candidate) {
            try {
                DB::transaction(function () use ($candidate, $channels, $publisher) {
                    $task = PublicationTask::lockForUpdate()->find($candidate->id);
                    $offer = $task?->publication?->offer;
                    if (! $offer || $offer->status() !== OfferStatus::ACTIVE || $offer->is_draft
                        || $task->status !== PublicationTaskStatus::SUCCESS || blank($task->external_id)
                        || $task->parentTask?->status !== PublicationTaskStatus::SUCCESS
                        || $task->parentTask->publication_id !== $task->publication_id || blank($task->parentTask->external_id)
                        || PublicationTask::hasUnconfirmedResult($task->result)
                        || $channels->unavailableReason('ok', $offer->agent) !== null
                        || (new OkPublicationAccess)->reason($task) !== null) {
                        return;
                    }
                    $results = $task->result ?? [];
                    $last = $this->lastPublication($results);
                    if (! $last || $last->copy()->addDays(3)->isFuture()) {
                        return;
                    }
                    $later = Offer::where('code', $offer->code)->where('id', '>', $offer->id);
                    if ((clone $later)->where(function ($query) use ($offer) {
                        $query->where('status', '!=', OfferStatus::ACTIVE->value)
                            ->orWhere('agent_id', '!=', $offer->agent_id)
                            ->orWhereHas('publications', fn ($tasks) => $tasks->where('channel', 'ok')->whereHas('tasks', fn ($tasks) => $tasks->where('operation', 'post')->where('status', 'success')));
                    })->exists()) {
                        return;
                    }
                    if (isset($results['recovery'])) {
                        RecoveryMedia::verified($offer, $task);
                    }
                    $legacyId = $task->publication->metadata['legacy_run_id'] ?? null;
                    $key = $legacyId !== null ? "ok-loop:{$legacyId}:{$last->timestamp}" : "ok-loop-task:{$task->id}:{$last->timestamp}";
                    $results['repeated_moment'] = $publisher->moment($offer, $offer->agent->okAccount, $key, $task->parentTask->external_id);
                    $results['moment_repeated_at'] = now()->toIso8601String();
                    $task->update(['result' => $results]);
                });
            } catch (Throwable $error) {
                $failed = true;
                Log::channel('ok-stories')->error('Не удалось повторить Момент', ['task_id' => $candidate->id, 'error_type' => $error::class, 'exception' => $error]);
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function lastPublication(array $result): ?Carbon
    {
        // Старую задачу без даты подтверждения нельзя считать опубликованной в день её создания.
        $repeated = array_key_exists('moment_repeated_at', $result) || isset($result['repeated_moment']);
        $value = $result[$repeated ? 'moment_repeated_at' : 'moment_published_at'] ?? null;
        if (! is_string($value) || ! Carbon::hasFormat($value, DATE_ATOM)) {
            return null;
        }

        $date = Carbon::createFromFormat(DATE_ATOM, $value);

        return $date && $date->toIso8601String() === $value ? $date : null;
    }
}
