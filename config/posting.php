<?php

return [
    'channels' => [
        'vk' => ['label' => 'ВКонтакте', 'enabled' => env('POSTING_VK_ENABLED', true), 'default' => true],
        'ok' => [
            'label' => 'Одноклассники',
            'enabled' => env('POSTING_OK_ENABLED', false),
            'default' => false,
            'handler' => \App\Services\Ok\OkPostingChannel::class,
            'job' => \App\Jobs\CreateOkPostJob::class,
            'log_channel' => 'ok',
        ],
    ],
];
