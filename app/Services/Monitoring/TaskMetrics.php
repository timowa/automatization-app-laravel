<?php

declare(strict_types=1);

namespace App\Services\Monitoring;

use App\Enums\PublicationTaskStatus;
use App\Enums\PublicationTaskType;
use App\Models\PublicationTask;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class TaskMetrics
{
    public function queue(PrometheusText $metrics): void
    {
        $config = config('queue.connections.database');
        $now = now()->timestamp;
        $jobs = DB::connection($config['connection'])->table($config['table'])
            ->selectRaw('SUM(CASE WHEN reserved_at IS NULL AND available_at <= ? THEN 1 ELSE 0 END) AS jobs_ready', [$now])
            ->selectRaw('SUM(CASE WHEN reserved_at IS NULL AND available_at > ? THEN 1 ELSE 0 END) AS jobs_delayed', [$now])
            ->selectRaw('COUNT(reserved_at) AS jobs_reserved')
            ->selectRaw('SUM(CASE WHEN reserved_at <= ? THEN 1 ELSE 0 END) AS expired', [$now - $config['retry_after']])
            ->selectRaw('MIN(CASE WHEN reserved_at IS NULL AND available_at <= ? THEN available_at END) AS oldest', [$now])
            ->first();

        foreach (['ready', 'delayed', 'reserved'] as $state) {
            $metrics->add('queue_jobs', 'Current database jobs across all queues.', (int) $jobs->{'jobs_'.$state}, ['state' => $state]);
        }
        $metrics->add('queue_expired_reservations', 'Reserved jobs past retry_after.', (int) $jobs->expired);
        $metrics->add('queue_oldest_ready_seconds', 'Time since the oldest unreserved ready job became available.', $now - ($jobs->oldest ?? $now));

        $failed = DB::connection(config('queue.failed.database'))->table(config('queue.failed.table'))->count();
        $metrics->add('queue_failed_jobs', 'Failed jobs currently retained in the database.', $failed);
    }

    public function publications(PrometheusText $metrics): void
    {
        $threshold = config('metrics.stuck_seconds');
        $limits = [];
        $bindings = [];
        foreach (PublicationTaskType::cases() as $type) {
            $seconds = match ($type) {
                PublicationTaskType::VK_UPLOAD_IMAGES => 630,
                PublicationTaskType::VK_UPLOAD_VIDEO, PublicationTaskType::OK_UPLOAD_VIDEO => 240,
                PublicationTaskType::VK_STORY, PublicationTaskType::VK_LOOP_STORY,
                PublicationTaskType::VK_CREATE_PRODUCT, PublicationTaskType::OK_MOMENT,
                PublicationTaskType::OK_PRODUCT => 210,
                PublicationTaskType::VK_DELETE_ARCHIVE_VIDEO => 150,
                default => 120,
            };
            $metrics->add('task_processing_threshold_seconds', 'Processing age limit per task type.', $seconds, ['type' => $type->value]);
            $limits[] = 'WHEN ? THEN ?';
            $bindings[] = $type->value;
            $bindings[] = now()->subSeconds($seconds)->toDateTimeString();
        }
        $bindings[] = now()->subSeconds($threshold)->toDateTimeString();
        $cutoff = 'CASE type '.implode(' ', $limits).' ELSE ? END';
        $this->delays($metrics, $threshold, $cutoff, $bindings);
        $this->completion($metrics);
        $rows = DB::table('publication_tasks')
            ->selectRaw('/*+ MAX_EXECUTION_TIME(2000) */ type, status, COUNT(*) AS amount')
            ->selectRaw("SUM(CASE WHEN updated_at <= ($cutoff) THEN 1 ELSE 0 END) AS stale", $bindings)
            ->groupBy('type', 'status')
            ->get();

        $counts = $stuck = [];
        foreach ($rows as $row) {
            $type = PublicationTaskType::tryFrom($row->type)?->value ?? 'other';
            $status = PublicationTaskStatus::tryFrom($row->status)?->value ?? 'other';
            $counts[$type][$status] = ($counts[$type][$status] ?? 0) + $row->amount;
            if ($status === PublicationTaskStatus::PROCESSING->value) {
                $stuck[$type] = ($stuck[$type] ?? 0) + $row->stale;
            }
        }

        $metrics->add('task_stuck_threshold_seconds', 'Fallback age for unknown tasks, dispatch and recurring stories.', $threshold);
        $types = array_column(PublicationTaskType::cases(), 'value');
        $statuses = array_fill_keys(array_column(PublicationTaskStatus::cases(), 'value'), 0);
        foreach (array_unique([...$types, ...array_keys($counts)]) as $type) {
            foreach (array_replace($statuses, $counts[$type] ?? []) as $status => $count) {
                $metrics->add('publication_tasks', 'Current publication task records by type and status.', (int) $count, compact('type', 'status'));
            }
            $metrics->add('stuck_tasks', 'Processing tasks without updates for at least the threshold.', (int) ($stuck[$type] ?? 0), compact('type'));
        }
    }

    private function completion(PrometheusText $metrics): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        $length = $sqlite ? 'json_array_length' : 'JSON_LENGTH';
        $aggregate = $sqlite ? 'json_group_array' : 'JSON_ARRAYAGG';
        $missing = $sqlite
            ? "EXISTS (SELECT value FROM json_each(p.metadata, '$.expected_actions') EXCEPT SELECT value FROM json_each(t.action_keys))"
            : "NOT JSON_CONTAINS(t.action_keys, JSON_EXTRACT(p.metadata, '$.expected_actions'))";
        $tasks = DB::table('publication_tasks')->groupBy('publication_id')
            ->selectRaw("publication_id, COUNT(*) AS amount, {$aggregate}(action_key) AS action_keys,
                SUM(CASE WHEN status = 'success' THEN 1 ELSE 0 END) AS successes,
                SUM(CASE WHEN status = 'skipped' THEN 1 ELSE 0 END) AS skipped,
                SUM(CASE WHEN status = 'cancelled' THEN 1 ELSE 0 END) AS cancelled");

        $rows = DB::table('publications as p')
            ->leftJoinSub($tasks, 't', 't.publication_id', '=', 'p.id')
            ->selectRaw("/*+ MAX_EXECUTION_TIME(2000) */ COUNT(*) AS amount, CASE
                WHEN p.state = 'skipped' THEN 'skipped'
                WHEN p.state <> 'tasks' OR t.amount IS NULL THEN 'incomplete'
                WHEN t.cancelled > 0 THEN 'cancelled'
                WHEN t.successes + t.skipped <> t.amount THEN 'incomplete'
                WHEN {$length}(p.metadata, '$.expected_actions') <> t.amount OR {$missing} THEN 'incomplete'
                WHEN t.skipped = t.amount OR p.reason IS NOT NULL THEN 'skipped'
                WHEN {$length}(p.metadata, '$.expected_actions') IS NULL THEN 'legacy'
                ELSE 'complete' END AS outcome")
            ->groupBy('outcome')->pluck('amount', 'outcome');

        foreach (['complete', 'incomplete', 'skipped', 'cancelled', 'legacy'] as $outcome) {
            $metrics->add('publications', 'Current publication plans by task completion, not remote verification.',
                (int) ($rows[$outcome] ?? 0), compact('outcome'));
        }
    }

    private function delays(PrometheusText $metrics, int $threshold, string $processingCutoff, array $bindings): void
    {
        // UNION исключает повтор одного узла даже при ошибочной циклической зависимости.
        $blocked = DB::selectOne(<<<'SQL'
            SELECT /*+ MAX_EXECUTION_TIME(2000) */ COUNT(*) AS amount, MIN(updated_at) AS oldest
            FROM (
                WITH RECURSIVE blocked AS (
                    SELECT id, publication_id, status, updated_at FROM publication_tasks WHERE status = 'failed'
                    UNION
                    SELECT child.id, child.publication_id, child.status, child.updated_at
                    FROM publication_tasks child JOIN blocked parent
                      ON child.dependent_task_id = parent.id AND child.publication_id = parent.publication_id
                    WHERE child.status = 'waiting'
                )
                SELECT updated_at FROM blocked WHERE status = 'waiting'
            ) blocked_tasks
            SQL);
        $this->age($metrics, 'blocked', (int) $blocked->amount, $blocked->oldest);
        $cutoff = now()->subSeconds($threshold);
        $dispatch = DB::table('publication_tasks')->whereIn('status', ['pending', 'queued'])
            ->where('updated_at', '<=', $cutoff)->selectRaw('COUNT(*) AS amount, MIN(updated_at) AS oldest')->first();
        $this->age($metrics, 'stale_dispatch', (int) $dispatch->amount, $dispatch->oldest);
        $loops = DB::table('vk_loop_stories')->where('is_active', true)->where('next_attempt_at', '<=', $cutoff)
            ->selectRaw('COUNT(*) AS amount, MIN(next_attempt_at) AS oldest')->first();
        $this->age($metrics, 'overdue_loop', (int) $loops->amount, $loops->oldest);

        $unknown = 0;
        $oldest = null;
        $rows = DB::table('publication_tasks')->whereNotNull('result')
            ->where(fn ($query) => $query->where('status', 'failed')
                ->orWhere(fn ($query) => $query->where('status', 'processing')->whereRaw("updated_at <= ($processingCutoff)", $bindings)))
            ->select('result', 'updated_at')->cursor();
        foreach ($rows as $row) {
            $result = json_decode($row->result, true);
            if (PublicationTask::hasUnconfirmedResult($result)) {
                $unknown++;
                $oldest = min($oldest ?? $row->updated_at, $row->updated_at);
            }
        }
        $this->age($metrics, 'unconfirmed', $unknown, $oldest);
    }

    private function age(PrometheusText $metrics, string $reason, int $count, ?string $oldest): void
    {
        $age = $oldest ? max(0, now()->timestamp - Carbon::parse($oldest)->timestamp) : 0;
        $metrics->add('publication_delays', 'Publication tasks or recurring stories requiring attention.', $count, compact('reason'));
        $metrics->add('publication_oldest_delay_seconds', 'Age of oldest record requiring attention.', $age, compact('reason'));
    }
}
