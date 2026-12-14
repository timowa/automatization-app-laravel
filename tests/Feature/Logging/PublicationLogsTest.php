<?php

declare(strict_types=1);

use App\Enums\PublicationTaskType;
use Tests\TestCase;

uses(TestCase::class);

it('keeps publication warnings and errors in the action directory of their own platform', function (): void {
    $actions = [
        'vk/posts' => [PublicationTaskType::VK_POST],
        'vk/images' => [PublicationTaskType::VK_UPLOAD_IMAGES],
        'vk/likes' => [PublicationTaskType::VK_LIKE],
        'vk/comments' => [PublicationTaskType::VK_COMMENT],
        'vk/stories' => [PublicationTaskType::VK_STORY, PublicationTaskType::VK_LOOP_STORY, PublicationTaskType::VK_END_LOOP_STORY],
        'vk/reposts' => [PublicationTaskType::VK_REPOST],
        'vk/products' => [PublicationTaskType::VK_CREATE_PRODUCT, PublicationTaskType::VK_EDIT_PRODUCT, PublicationTaskType::VK_ARCHIVE_PRODUCT],
        'ok/posts' => [PublicationTaskType::OK_POST],
        'ok/stories' => [PublicationTaskType::OK_MOMENT],
        'ok/reposts' => [PublicationTaskType::OK_REPOST],
        'ok/products' => [PublicationTaskType::OK_PRODUCT, PublicationTaskType::OK_CLOSE_PRODUCT],
    ];

    foreach ($actions as $directory => $types) {
        foreach ($types as $type) {
            $channel = config('logging.channels.'.$type->logChannel());
            expect($channel)->toMatchArray([
                'driver' => 'daily',
                'level' => 'warning',
                'path' => storage_path('logs/'.$directory.'/error.log'),
            ]);
        }
    }
});
