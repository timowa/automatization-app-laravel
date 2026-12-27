<?php

declare(strict_types=1);

namespace App\Services\Vk;

use App\Exceptions\VkStoryUploadRetryableException;
use App\Helpers\VkApiErrorInspector;
use Illuminate\Support\Facades\Log;
use Throwable;
use VK\Exceptions\VKApiException;
use VK\Exceptions\VKClientException;

final class VkImageAttempts
{
    public const LIMIT = 5;

    public function __construct(private readonly int $pauseMicroseconds = 200_000) {}

    public function run(string $channel, callable $send, array $context = []): mixed
    {
        for ($attempt = 1; ; $attempt++) {
            $started = hrtime(true);
            $details = [];

            try {
                return $send($attempt, $details);
            } catch (Throwable $e) {
                Log::channel($channel)->warning('Ошибка при загрузке изображения ВКонтакте', [
                    'attempt' => $attempt,
                    'limit' => self::LIMIT,
                    'duration_ms' => (int) ((hrtime(true) - $started) / 1_000_000),
                    'http_status' => ($e instanceof VkImageUploadFailure ? ($e->diagnostics['http_status'] ?? null) : null)
                        ?? $details['http_status'] ?? self::sdkHttpStatus($e),
                    'vk_code' => $e instanceof VKApiException ? $e->getErrorCode() : null,
                    'failure' => $e::class,
                ] + ($e instanceof VkImageUploadFailure ? $e->diagnostics : []) + $details + $context);

                if ($attempt === self::LIMIT || ! $this->isRetryable($e)) {
                    throw $e;
                }

                if ($this->pauseMicroseconds > 0) {
                    usleep(min(800_000, $attempt * $this->pauseMicroseconds) + random_int(0, 80_000));
                }
            }
        }
    }

    private function isRetryable(Throwable $e): bool
    {
        if ($e instanceof VkStoryUploadRetryableException) {
            return true;
        }

        if ($e instanceof VkImageUploadFailure) {
            return $e->retryable;
        }

        return ! $e instanceof VkImageSaveUncertain
            && (VkApiErrorInspector::isVkUnknownError($e)
                || VkApiErrorInspector::isHttp405($e)
                || VkApiErrorInspector::isTimeout($e)
                || (self::sdkHttpStatus($e) ?? 0) >= 500
                || ($e instanceof VKClientException && preg_match('/cURL error (?:6|7|18|52|55|56):/', $e->getMessage()) === 1)
                || ($e instanceof VKApiException && $e->getErrorCode() === 6));
    }

    public static function sdkHttpStatus(Throwable $e): ?int
    {
        if ($e instanceof VkImageSaveUncertain) {
            return $e->httpStatus;
        }

        if ($e instanceof VKClientException && preg_match('/^Invalid http status: ([1-5][0-9]{2})$/D', $e->getMessage(), $match)) {
            return (int) $match[1];
        }

        return null;
    }
}
