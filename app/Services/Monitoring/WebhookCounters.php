<?php

declare(strict_types=1);

namespace App\Services\Monitoring;

use Illuminate\Support\Facades\File;
use RuntimeException;

final class WebhookCounters
{
    private const HTTP_CLASSES = ['2xx', '3xx', '4xx', '5xx'];

    private const RESULTS = ['accepted', 'duplicate', 'skipped', 'draft'];

    /** @param list<array{offer_id: int, result: string}> $offers */
    public function record(int $status, array $offers): void
    {
        $path = config('metrics.counters');
        // Один файл для всех процессов FPM. Блокируем только писателей, уже после отправки ответа.
        $lock = fopen($path.'.lock', 'c');
        if (! $lock || ! flock($lock, LOCK_EX)) {
            throw new RuntimeException('Cannot lock webhook counters');
        }

        try {
            $counts = $this->read();
            $counts[intdiv($status, 100).'xx']++;
            foreach ($offers as $offer) {
                $counts[$offer['result']]++;
            }
            File::replace($path, json_encode($counts, JSON_THROW_ON_ERROR), 0600);
        } finally {
            fclose($lock);
        }
    }

    public function collect(PrometheusText $metrics): void
    {
        if (! is_writable(dirname(config('metrics.counters')))) {
            throw new RuntimeException('Webhook counter directory is not writable');
        }

        $counts = $this->read();
        foreach (self::HTTP_CLASSES as $class) {
            $metrics->add('webhook_requests_total', 'Completed POST /offer requests by HTTP class.', $counts[$class], ['class' => $class]);
        }
        foreach (self::RESULTS as $result) {
            $metrics->add('webhook_offers_total', 'Committed offers by initial ingestion outcome.', $counts[$result], compact('result'));
        }
        $total = $counts['accepted'] + $counts['skipped'] + $counts['duplicate'] + $counts['draft'];
        $metrics->add('webhook_duplicate_ratio', 'Fraction of duplicate offers since counter initialization.', $total ? $counts['duplicate'] / $total : 0);
    }

    /** @return array<string, int> */
    private function read(): array
    {
        $path = config('metrics.counters');
        $empty = array_fill_keys([...self::HTTP_CLASSES, ...self::RESULTS], 0);

        return is_file($path) ? json_decode(File::get($path), true, flags: JSON_THROW_ON_ERROR) + $empty : $empty;
    }
}
