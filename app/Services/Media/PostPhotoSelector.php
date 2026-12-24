<?php

declare(strict_types=1);

namespace App\Services\Media;

use App\Models\OfferImage;

final class PostPhotoSelector
{
    /** @param iterable<OfferImage> $images
     *  @return list<OfferImage>
     */
    public function select(iterable $images, int $slots, ?int $vkOwnerId = null): array
    {
        $quotas = $vkOwnerId === null ? [4, 1, 1, 0] : [6, 2, 2, 0];
        $slots = min($slots, array_sum($quotas));
        $groups = [[], [], [], []];
        $urls = [];
        $mediaIds = [];

        foreach ($images as $image) {
            if (isset($urls[$image->original_url]) || ($vkOwnerId !== null
                && ($image->vk_owner_id !== $vkOwnerId || $image->media_id <= 0 || isset($mediaIds[$image->media_id])))) {
                continue;
            }

            $urls[$image->original_url] = true;
            if ($vkOwnerId !== null) {
                $mediaIds[$image->media_id] = true;
            }
            $category = match (mb_strtolower(trim($image->type ?? ''), 'UTF-8')) {
                'интерьер', 'interior' => 0,
                'экстерьер', 'exterior' => 1,
                'инфраструктура', 'infrastructure' => 2,
                default => 3,
            };
            $groups[$category][] = $image;
        }

        $counts = [0, 0, 0, 0];
        foreach ($quotas as $category => $quota) {
            if ($slots > 0 && $quota > 0 && $groups[$category] !== []) {
                $counts[$category]++;
                $slots--;
            }
        }
        foreach ([$quotas, array_map(count(...), $groups)] as $limits) {
            foreach ($limits as $category => $limit) {
                $extra = min($slots, max(0, min($limit, count($groups[$category])) - $counts[$category]));
                $counts[$category] += $extra;
                $slots -= $extra;
            }
        }

        return array_merge(...array_map(
            static fn (array $group, int $count): array => array_slice($group, 0, $count),
            $groups,
            $counts,
        ));
    }
}
