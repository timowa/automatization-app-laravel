<?php

declare(strict_types=1);

namespace App\Services\Posting\Recovery;

use DomainException;
use Illuminate\Support\Facades\DB;

final class RecoveryQueue
{
    public static function ensureEmptyFor(array $ids): void
    {
        // Не десериализуем задания и не выводим их содержимое. Учитываем также отложенные повторы.
        $queue = config('queue.connections.database');
        $jobs = DB::connection($queue['connection'])->table($queue['table'])->where('payload', 'like', '%taskId%');
        foreach ($jobs->select('payload')->cursor() as $row) {
            $command = json_decode($row->payload, true)['data']['command'] ?? '';
            if (is_string($command) && preg_match('/taskId";i:(\d+);/', $command, $match)
                && in_array((int) $match[1], $ids, true)) {
                throw new DomainException("В очереди есть задание для задачи №{$match[1]}.");
            }
        }
    }
}
