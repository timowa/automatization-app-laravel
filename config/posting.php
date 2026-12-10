<?php

return [
    'channels' => [
        'vk' => ['label' => 'ВКонтакте', 'enabled' => env('POSTING_VK_ENABLED', true), 'default' => true],
        'ok' => [
            'label' => 'Одноклассники',
            'enabled' => env('POSTING_OK_ENABLED', false),
            'default' => false,
            'agent_groups' => json_decode((string) env('OK_AGENT_GROUPS', '{}'), true, flags: JSON_THROW_ON_ERROR),
            'handler' => \App\Services\Ok\OkPostingChannel::class,
            'job' => \App\Jobs\CreateOkPostJob::class,
            'log_channel' => 'ok',
        ],
    ],
];
