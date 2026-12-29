<?php

declare(strict_types=1);

use App\Services\Vk\VkApiService;

it('selects only configured VK repost groups with explicit posting permission', function (): void {
    $items = [
        ['id' => 1, 'can_post' => 1],
        ['id' => 2, 'can_post' => true],
        ['id' => 3, 'can_post' => 0],
        ['id' => 4, 'can_post' => false],
        ['id' => 5],
        ['id' => 6, 'can_post' => 1],
        ['id' => 1, 'can_post' => 1],
    ];

    expect(VkApiService::groupIdsUserCanPost($items, ['1', 2, 3, 4, 5]))->toBe([1, 2])
        ->and(VkApiService::groupIdsUserCanPost($items, [3, 4, 5]))->toBe([]);
});
