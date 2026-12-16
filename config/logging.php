<?php

use App\Logging\ConfigureStructuredLogging;
use Monolog\Handler\NullHandler;
use Monolog\Handler\StreamHandler;
use Monolog\Handler\SyslogUdpHandler;
use Monolog\Processor\PsrLogMessageProcessor;

$jsonTap = static fn (string $channel): array => [
    'tap' => [ConfigureStructuredLogging::class.':'.$channel],
];

$socialChannels = [];
$paths = json_decode(file_get_contents(__DIR__.'/social-log-paths.json'), true, flags: JSON_THROW_ON_ERROR);
foreach ($paths as $channel => $directory) {
    $socialChannels[$channel] = [
        'driver' => 'daily',
        'path' => storage_path("logs/{$directory}/error.log"),
        'level' => 'warning',
        'days' => 7,
        'replace_placeholders' => true,
        ...$jsonTap($channel),
    ];
}

return [
    'default' => env('LOG_CHANNEL', 'stack'),

    'commit_sha' => env('APP_COMMIT_SHA'),

    'deprecations' => [
        'channel' => env('LOG_DEPRECATIONS_CHANNEL', 'null'),
        'trace' => env('LOG_DEPRECATIONS_TRACE', false),
    ],

    'channels' => [

        'stack' => [
            'driver' => 'stack',
            'channels' => explode(',', (string) env('LOG_STACK', 'single')),
            'ignore_exceptions' => true,
        ],

        'single' => [
            'driver' => 'single',
            'path' => storage_path('logs/laravel.log'),
            'level' => env('LOG_LEVEL', 'debug'),
            'replace_placeholders' => true,
            ...$jsonTap('single'),
        ],

        'daily' => [
            'driver' => 'daily',
            'path' => storage_path('logs/laravel.log'),
            'level' => env('LOG_LEVEL', 'debug'),
            'days' => env('LOG_DAILY_DAYS', 7),
            'replace_placeholders' => true,
            ...$jsonTap('daily'),
        ],

        ...$socialChannels,

        'posting' => [
            'driver' => 'daily',
            'path' => storage_path('logs/posting/error.log'),
            'level' => 'warning',
            'days' => 14,
            ...$jsonTap('posting'),
        ],

        'monitoring' => [
            'driver' => 'daily',
            'path' => storage_path('logs/monitoring/events.log'),
            'level' => 'info',
            'days' => 7,
            'locking' => true,
            ...$jsonTap('monitoring'),
        ],

        'job' => [
            'driver' => 'daily',
            'path' => storage_path('logs/job.log'),
            'level' => 'info',
            'days' => 7,
            'replace_placeholders' => true,
            ...$jsonTap('job'),
        ],

        'llm' => [
            'driver' => 'daily',
            'path' => storage_path('logs/llm/error.log'),
            'level' => 'warning',
            'days' => 7,
            'replace_placeholders' => true,
            ...$jsonTap('llm'),
        ],

        'slack' => [
            'driver' => 'slack',
            'url' => env('LOG_SLACK_WEBHOOK_URL'),
            'username' => env('LOG_SLACK_USERNAME', env('APP_NAME', 'Laravel')),
            'emoji' => env('LOG_SLACK_EMOJI', ':boom:'),
            'level' => env('LOG_LEVEL', 'critical'),
            'replace_placeholders' => true,
        ],

        'papertrail' => [
            'driver' => 'monolog',
            'level' => env('LOG_LEVEL', 'debug'),
            'handler' => env('LOG_PAPERTRAIL_HANDLER', SyslogUdpHandler::class),
            'handler_with' => [
                'host' => env('PAPERTRAIL_URL'),
                'port' => env('PAPERTRAIL_PORT'),
                'connectionString' => 'tls://'.env('PAPERTRAIL_URL').':'.env('PAPERTRAIL_PORT'),
            ],
            'processors' => [PsrLogMessageProcessor::class],
        ],

        'stderr' => [
            'driver' => 'monolog',
            'level' => env('LOG_LEVEL', 'debug'),
            'handler' => StreamHandler::class,
            'handler_with' => [
                'stream' => 'php://stderr',
            ],
            'formatter' => env('LOG_STDERR_FORMATTER'),
            'processors' => [PsrLogMessageProcessor::class],
        ],

        'syslog' => [
            'driver' => 'syslog',
            'level' => env('LOG_LEVEL', 'debug'),
            'facility' => env('LOG_SYSLOG_FACILITY', LOG_USER),
            'replace_placeholders' => true,
        ],

        'errorlog' => [
            'driver' => 'errorlog',
            'level' => env('LOG_LEVEL', 'debug'),
            'replace_placeholders' => true,
        ],

        'null' => [
            'driver' => 'monolog',
            'handler' => NullHandler::class,
        ],

        'emergency' => [
            'path' => storage_path('logs/laravel.log'),
        ],

    ],

];
