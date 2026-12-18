<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Helpers\VkApiErrorInspector;
use Throwable;
use VK\Exceptions\VKClientException;

final class VkStoryUploadRetryableException extends VkStoryNotSavedException
{
    public static function fromUploadFailure(Throwable $error): ?self
    {
        $reason = match (true) {
            VkApiErrorInspector::isVkUnknownError($error) => 'ВКонтакте вернул неизвестную ошибку (код 1).',
            VkApiErrorInspector::isHttp405($error) => 'ВКонтакте не принял загрузку фото истории (ответ 405).',
            VkApiErrorInspector::isTimeout($error) => 'Время ожидания загрузки фото истории во ВКонтакте истекло.',
            $error instanceof VKClientException && preg_match('/^Invalid http status: (?:429|5\d{2})$/', $error->getMessage()) === 1
                => 'Сервер ВКонтакте временно недоступен при загрузке фото истории.',
            default => null,
        };

        return $reason === null ? null : new self($reason, previous: $error);
    }
}
