<?php

declare(strict_types=1);

namespace App\Services\Monitoring;

use Throwable;

final readonly class MetricsExporter
{
    public function __construct(
        private ServerMetrics $server,
        private TaskMetrics $tasks,
        private WebhookCounters $webhooks,
    ) {}

    public function render(): string
    {
        $health = new PrometheusText;
        $output = '';
        foreach ([
            'server' => $this->server->collect(...),
            'queue' => $this->tasks->queue(...),
            'tasks' => $this->tasks->publications(...),
            'webhooks' => $this->webhooks->collect(...),
        ] as $source => $collect) {
            $metrics = new PrometheusText;
            try {
                $collect($metrics);
                $output .= $metrics->render();
                $up = 1;
            } catch (Throwable) {
                // Не публикуем частичные данные или текст ошибки подключения.
                $up = 0;
            }
            $health->add('collector_up', 'Whether the collector completed successfully.', $up, ['collector' => $source]);
        }

        return $output.$health->render();
    }
}
