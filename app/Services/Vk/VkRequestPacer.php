<?php

declare(strict_types=1);

namespace App\Services\Vk;

use Illuminate\Support\Facades\Cache;
use Psr\Http\Message\RequestInterface;

final class VkRequestPacer
{
    private const INTERVAL_MICROSECONDS = 350_000;

    public function __invoke(RequestInterface $request): RequestInterface
    {
        if ($request->getUri()->getHost() !== 'api.vk.com') {
            return $request;
        }

        $this->wait();

        return $request;
    }

    public function wait(): void
    {
        // Один интервал на все воркеры и планировщик, включая повторные обращения.
        Cache::lock('vk:api:pace', 3)->block(10, static function (): void {
            $next = (int) Cache::get('vk:api:next', 0);
            $remaining = $next - (int) (microtime(true) * 1_000_000);
            if ($remaining > 0) {
                usleep(min(self::INTERVAL_MICROSECONDS, $remaining));
            }
            Cache::put('vk:api:next', (int) (microtime(true) * 1_000_000) + self::INTERVAL_MICROSECONDS, 3);
        });
    }
}
