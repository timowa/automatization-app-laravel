<?php

declare(strict_types=1);

namespace App\Services\Monitoring;

use App\Enums\PublicationTaskStatus;
use App\Enums\PublicationTaskType;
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
        $rows = DB::table('publication_tasks')
            ->selectRaw('/*+ MAX_EXECUTION_TIME(2000) */ type, status, COUNT(*) AS amount')
            ->selectRaw('SUM(CASE WHEN updated_at <= ? THEN 1 ELSE 0 END) AS stale', [now()->subSeconds($threshold)])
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

        $metrics->add('task_stuck_threshold_seconds', 'Age threshold for processing tasks.', $threshold);
        $types = array_column(PublicationTaskType::cases(), 'value');
        $statuses = array_fill_keys(array_column(PublicationTaskStatus::cases(), 'value'), 0);
        foreach (array_unique([...$types, ...array_keys($counts)]) as $type) {
            foreach (array_replace($statuses, $counts[$type] ?? []) as $status => $count) {
                $metrics->add('publication_tasks', 'Current publication task records by type and status.', (int) $count, compact('type', 'status'));
            }
            $metrics->add('stuck_tasks', 'Processing tasks without updates for at least the threshold.', (int) ($stuck[$type] ?? 0), compact('type'));
        }
    }
}
