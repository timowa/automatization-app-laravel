<?php

declare(strict_types=1);

namespace App\Services\Posting\Recovery;

use DomainException;

/** Только шесть цепочек из docs/recovery-review-2026-12-19.md. */
final class RemainingPublications
{
    // Канал, снимок, агент, сценарий, день декабря, последний снимок, источник фото, число фото, целевые задачи.
    private const RUNS = [
        63 => ['ok', 153, 52, 'sale', 14, 153, 153, 1, [367, 368]],
        78 => ['ok', 165, 12, 'sale', 15, 178, 165, 10, [425, 426]],
        79 => ['vk', 168, 60, 'rent', 15, 171, 171, 9, [430, 432]],
        81 => ['ok', 170, 52, 'rent', 15, 170, 170, 4, [433, 434]],
        94 => ['vk', 190, 12, 'rent', 17, 203, 203, 10, [478, 480]],
        96 => ['vk', 192, 60, 'rent', 17, 192, 192, 9, [485]],
    ];

    public static function plans(?int $only): array
    {
        $plans = [];
        foreach (self::RUNS as $id => [$channel, $offer, $agent, $scenario, $day, $latest, $source, $count, $targets]) {
            if ($only !== null && $only !== $id) {
                continue;
            }

            $plans[$id] = compact('id', 'channel', 'offer', 'agent', 'scenario', 'day', 'latest', 'source', 'count', 'targets');
        }

        return $plans ?: throw new DomainException('Публикации нет в списке из шести цепочек.');
    }

    /** Без явно выбранных действий выводится только текущее состояние. */
    public static function decisions(array $plan, array $options): array
    {
        if (! $options) {
            return [];
        }

        if ($plan['channel'] === 'ok') {
            $post = $options['post'] ?? '';
            $moment = $options['moment'] ?? '';
            if (array_diff(array_keys($options), ['post', 'moment', 'profile'])
                || ! in_array($moment, ['skip', 'send'], true)
                || ($post === 'skip' && ($moment !== 'skip' || isset($options['profile'])))
                || ($post !== 'skip' && (! self::validId($options['profile'] ?? '')
                    || ($post !== 'send' && ! self::validId($post))))) {
                throw new DomainException('Укажите решение по посту, Моменту и проверенному профилю ОК.');
            }

            return ['post' => $post, 'moment' => $moment, 'profile' => $options['profile'] ?? null];
        }

        $story = $options['story'] ?? '';
        $hasProducts = count($plan['targets']) === 2;
        if (array_diff(array_keys($options), ['story', 'products']) || isset($options['products']) !== $hasProducts) {
            throw new DomainException('Укажите решения только для истории и имеющейся задачи товаров.');
        }
        if ($story !== 'skip') {
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $story);
            if (! $date || $date->format('Y-m-d') !== $story || $story <= today()->toDateString()) {
                throw new DomainException('Укажите будущий день выпуска в формате ГГГГ-ММ-ДД или skip.');
            }
        }

        $groups = [];
        if ($hasProducts && $options['products'] !== 'skip') {
            foreach (explode(',', $options['products']) as $row) {
                [$group, $product] = array_pad(explode(':', $row, 2), 2, '');
                if (! self::validId($group) || isset($groups[$group])
                    || ($product !== 'missing' && ! self::validId($product))) {
                    throw new DomainException('Для каждой исходной группы укажите один результат сверки товара.');
                }
                $groups[(int) $group] = $product === 'missing' ? 'missing' : (int) $product;
            }
            if ($plan['id'] === 94 && count($groups) !== 5) {
                throw new DomainException('Нужны результаты проверки всех пяти исходных групп.');
            }
            ksort($groups);
        }

        return compact('story', 'groups');
    }

    private static function validId(string $value): bool
    {
        return (int) $value > 0 && (string) (int) $value === $value;
    }
}
