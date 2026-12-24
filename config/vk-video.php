<?php

return [
    'enabled' => env('VK_VIDEO_ENABLED', false),
    'source_hosts' => explode(',', env('VK_VIDEO_SOURCE_HOSTS', 'abakan.brokerplus.ru')),
    'upload_domains' => explode(',', env('VK_VIDEO_UPLOAD_DOMAINS', 'vk.com,vkvideo.ru,userapi.com,vk.me')),
    'directory' => storage_path('app/private/vk-videos'),
    'max_bytes' => 100 * 1024 * 1024,
    'storage_bytes' => 5 * 1024 * 1024 * 1024,
    'reserve_bytes' => 512 * 1024 * 1024,
];
