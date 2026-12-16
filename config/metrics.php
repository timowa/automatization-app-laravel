<?php

declare(strict_types=1);

$token = env('METRICS_TOKEN');

return [
    'token' => is_string($token) ? trim($token) : '',
    'stuck_seconds' => max(1, (int) env('METRICS_STUCK_SECONDS', 600)),
    'counters' => storage_path('framework/cache/webhook-counters.json'),
];
