<?php

declare(strict_types=1);

use App\Models\OfferImage;
use App\Services\Media\PostPhotoSelector;

it('fills photo quotas and uses the next candidate when one is unavailable', function (): void {
    $images = [];
    foreach (['i' => [10, '  ИНТЕРЬЕР '], 'e' => [2, 'Exterior'], 'f' => [2, 'инфраструктура']] as $group => [$count, $type]) {
        for ($index = 1; $index <= $count; $index++) {
            $images[] = new OfferImage([
                'original_url' => "{$group}{$index}",
                'type' => $type,
                'vk_owner_id' => 52,
                'media_id' => count($images) + 1,
            ]);
        }
    }

    $selector = new PostPhotoSelector;
    $urls = fn (array $chosen): array => array_map(fn (OfferImage $image) => $image->original_url, $chosen);
    expect($urls($selector->select($images, 10, 52)))->toBe(['i1', 'i2', 'i3', 'i4', 'i5', 'i6', 'e1', 'e2', 'f1', 'f2'])
        ->and($urls($selector->select($images, 6)))->toBe(['i1', 'i2', 'i3', 'i4', 'e1', 'f1']);

    $images[10]->vk_owner_id = 53;
    expect($urls($selector->select($images, 10, 52)))->toBe(['i1', 'i2', 'i3', 'i4', 'i5', 'i6', 'i7', 'e2', 'f1', 'f2']);
    unset($images[10]);
    expect($urls($selector->select($images, 6)))->toBe(['i1', 'i2', 'i3', 'i4', 'e2', 'f1']);
});
