<?php

use App\Services\Ok\OkPostingChannel;
use App\Services\Ok\OkPublicationPlanner;
use App\Services\Vk\VkPublicationPlanner;

return [
    'channels' => [
        'vk' => [
            'label' => 'ВКонтакте',
            'enabled' => env('POSTING_VK_ENABLED', true),
            'default' => true,
            'planner' => VkPublicationPlanner::class,
            'internal_actions' => true,
            'account_relation' => 'vkUser',
            'log_channel' => 'vk-planning',
        ],
        'ok' => [
            'label' => 'Одноклассники',
            'enabled' => env('POSTING_OK_ENABLED', false),
            'default' => false,
            'handler' => OkPostingChannel::class,
            'planner' => OkPublicationPlanner::class,
            'log_channel' => 'ok-planning',
        ],
    ],
];
