<?php

use App\Logging\ConfigureStructuredLogging;
use Monolog\Handler\NullHandler;
use Monolog\Handler\StreamHandler;
use Monolog\Handler\SyslogUdpHandler;
use Monolog\Processor\PsrLogMessageProcessor;

$jsonTap = static fn (string $channel): array => [
    'tap' => [ConfigureStructuredLogging::class.':'.$channel],
];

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

        'vk' => [
            'driver' => 'daily',
            'path' => storage_path('logs/vk/posts/error.log'),
            'level' => 'warning',
            'days' => 7,
            'replace_placeholders' => true,
            ...$jsonTap('vk'),
        ],

        'vk-reposts' => [
            'driver' => 'daily',
            'path' => storage_path('logs/vk/reposts/error.log'),
            'level' => 'warning',
            'days' => 7,
            'replace_placeholders' => true,
            ...$jsonTap('vk-reposts'),
        ],

        'vk-products' => [
            'driver' => 'daily',
            'path' => storage_path('logs/vk/products/error.log'),
            'level' => 'warning',
            'days' => 7,
            'replace_placeholders' => true,
            ...$jsonTap('vk-products'),
        ],

        'vk-sync' => [
            'driver' => 'daily',
            'path' => storage_path('logs/vk/sync/error.log'),
            'level' => 'info',
            'days' => 7,
            'replace_placeholders' => true,
            ...$jsonTap('vk-sync'),
        ],

        'vk-images' => [
            'driver' => 'daily',
            'path' => storage_path('logs/vk/images/error.log'),
            'level' => 'info',
            'days' => 7,
            'replace_placeholders' => true,
            ...$jsonTap('vk-images'),
        ],

        'check_tokens' => [
            'driver' => 'daily',
            'path' => storage_path('logs/vk/tokens/error.log'),
            'level' => 'info',
            'days' => 7,
            'replace_placeholders' => true,
            ...$jsonTap('check_tokens'),
        ],

        'stats' => [
            'driver' => 'daily',
            'path' => storage_path('logs/vk/stats/error.log'),
            'level' => 'info',
            'days' => 7,
            'replace_placeholders' => true,
            ...$jsonTap('stats'),
        ],

        'ok' => [
            'driver' => 'daily',
            'path' => storage_path('logs/ok/posts/error.log'),
            'level' => 'warning',
            'days' => 7,
            'replace_placeholders' => true,
            ...$jsonTap('ok'),
        ],

        'ok-images' => [
            'driver' => 'daily',
            'path' => storage_path('logs/ok/images/error.log'),
            'level' => 'warning',
            'days' => 7,
            'replace_placeholders' => true,
            ...$jsonTap('ok-images'),
        ],

        'ok-reposts' => [
            'driver' => 'daily',
            'path' => storage_path('logs/ok/reposts/error.log'),
            'level' => 'warning',
            'days' => 7,
            'replace_placeholders' => true,
            ...$jsonTap('ok-reposts'),
        ],

        'ok-products' => [
            'driver' => 'daily',
            'path' => storage_path('logs/ok/products/error.log'),
            'level' => 'warning',
            'days' => 7,
            'replace_placeholders' => true,
            ...$jsonTap('ok-products'),
        ],

        'ok-stories' => [
            'driver' => 'daily',
            'path' => storage_path('logs/ok/Stories/error.log'),
            'level' => 'warning',
            'days' => 7,
            'replace_placeholders' => true,
            ...$jsonTap('ok-stories'),
        ],

        'ok-auth' => [
            'driver' => 'daily',
            'path' => storage_path('logs/ok/auth/error.log'),
            'level' => 'warning',
            'days' => 7,
            'replace_placeholders' => true,
            ...$jsonTap('ok-auth'),
        ],

        'posting' => [
            'driver' => 'daily',
            'path' => storage_path('logs/posting/error.log'),
            'level' => 'warning',
            'days' => 14,
            ...$jsonTap('posting'),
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
