<?php

declare(strict_types=1);

namespace App\Services\Posting\Recovery;

use DomainException;

/** Закрытый список из docs/recovery-review-2026-12-18.md. Новые задачи в него не добавляются. */
final class DecemberCancellationPlan
{
    public const REVIEW = '2026-12-18-v1';

    public const CUTOFF = '2026-12-17 11:48:00';

    // Публикация => [снимок, агент, сценарий, день декабря, последний снимок со всеми копиями, ID задач].
    private const UPLOADS = [
        1 => [4, 12, 'rent', 1, 4, [1, 2, 3, 4, 5, 6]],
        2 => [5, 51, 'rent', 1, 5, [7, 8, 9, 10, 11, 12]],
        3 => [6, 51, 'sale', 1, 10, [13, 14, 15, 16, 17, 18]],
        4 => [7, 35, 'sale', 1, 12, [19, 20, 21, 22, 23, 24]],
        5 => [10, 51, 'price_changed', 1, 10, [25, 26, 27, 28, 29, 30]],
        6 => [11, 51, 'sale', 1, 15, [31, 32, 33, 34, 35, 36]],
        7 => [13, 12, 'sale', 1, 24, [37, 38, 39, 40, 41, 42]],
        8 => [18, 40, 'sale', 1, 18, [43, 44, 45, 46, 47, 48]],
        9 => [23, 12, 'sale', 1, 23, [49, 50, 51, 52, 53, 54]],
        10 => [25, 25, 'sale', 1, 27, [55, 56, 57, 58, 59, 60]],
        11 => [26, 28, 'rent', 1, 26, [61, 62, 63, 64, 65, 66]],
        12 => [28, 28, 'rent', 2, 29, [67, 68, 69, 70, 71, 72]],
        13 => [31, 35, 'sale', 2, 31, [73, 74, 75, 76, 77, 78]],
        14 => [32, 40, 'sale', 2, 33, [79, 80, 81, 82, 83, 84]],
        15 => [35, 51, 'sale', 2, 35, [85, 86, 87, 88, 89, 90]],
        16 => [36, 51, 'sale', 2, 36, [91, 92, 93, 94, 95, 96]],
        17 => [37, 51, 'sale', 2, 37, [97, 98, 99, 100, 101, 102]],
        18 => [38, 46, 'sale', 2, 38, [103, 104, 105, 106, 107, 108]],
        19 => [39, 52, 'sale', 2, 40, [109, 110, 111, 112, 113, 114]],
        20 => [41, 52, 'sale', 2, 41, [115, 116, 117, 118, 119, 120]],
        24 => [49, 51, 'sale', 4, 49, [139, 140, 141, 142, 143, 144]],
        30 => [65, 51, 'rent', 7, 74, [175, 176, 177, 178, 179, 180]],
        42 => [93, 26, 'rent', 8, 94, [247, 248, 249, 250, 251, 252]],
        43 => [96, 26, 'rent', 8, 96, [253, 254, 255, 256, 257, 258]],
    ];

    // В этих публикациях пост уже создан. Успешные шаги только проверяем.
    private const PARTIAL = [
        21 => [42, 52, 'sale', 2, 42, [121, 122, 123, 124, 125, 126]],
        25 => [50, 46, 'rent', 4, 62, [145, 146, 147, 148, 149, 150]],
        28 => [62, 46, 'rent_out', 5, 62, [163, 164, 165, 166, 167, 168]],
        29 => [64, 31, 'sale', 6, 64, [169, 170, 171, 172, 173, 174]],
        82 => [172, 60, 'rent', 15, 193, [435, 436, 437, 438, 439, 440]],
        97 => [193, 60, 'rent_out', 17, 193, [488, 489, 490, 491, 492, 493]],
    ];

    public static function publications(?int $only): array
    {
        $plans = [];
        foreach (self::UPLOADS + self::PARTIAL as $id => [$offer, $agent, $scenario, $day, $latest, $ids]) {
            if ($only !== null && $id !== $only) {
                continue;
            }

            [$upload, $post, $repost, $story, $comment, $product] = $ids;
            $accepted = match ($id) {
                3, 25, 82 => $latest,
                default => $offer,
            };
            $reason = in_array($accepted, [62, 193], true)
                ? 'Объект в архиве. Старая публикация отменена.'
                : 'Срок публикации прошёл. Отменено без повторной отправки.';

            // Тип, исходный статус, родитель. №30 не зависит от №25.
            if (isset(self::UPLOADS[$id])) {
                $targets = [
                    $upload => ['vk_upload_images', 'failed', null],
                    $post => ['vk_post', 'waiting', $upload],
                    $repost => ['vk_repost', 'waiting', $post],
                    $story => ['vk_loop_story', 'waiting', $post],
                    $comment => ['vk_comment', 'waiting', $post],
                    $product => $id === 5 ? ['vk_edit_product', 'failed', null] : ['vk_create_product', 'waiting', $post],
                ];
            } else {
                $targets = [$story => [$scenario === 'rent_out' ? 'vk_story' : 'vk_loop_story', 'failed', $post]];
                if ($id === 82) {
                    $targets[440] = ['vk_create_product', 'failed', 436];
                }
            }

            $plans[$id] = compact('offer', 'agent', 'scenario', 'day', 'latest', 'accepted', 'ids', 'reason', 'targets');
        }

        if ($plans === []) {
            throw new DomainException('Публикация не входит в список от 18 декабря.');
        }

        return $plans;
    }
}
