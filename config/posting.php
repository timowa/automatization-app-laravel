<?php

use App\Services\Ok\OkPostingChannel;

return [
    'channels' => [
        'vk' => ['label' => 'ВКонтакте', 'enabled' => env('POSTING_VK_ENABLED', true), 'default' => true, 'log_channel' => 'vk-planning'],
        'ok' => [
            'label' => 'Одноклассники',
            'enabled' => env('POSTING_OK_ENABLED', false),
            'default' => false,
            'handler' => OkPostingChannel::class,
            'log_channel' => 'ok-planning',
        ],
    ],
];
