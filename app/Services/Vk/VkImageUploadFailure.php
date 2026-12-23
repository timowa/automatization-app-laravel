<?php

declare(strict_types=1);

namespace App\Services\Vk;

use RuntimeException;

final class VkImageUploadFailure extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly bool $retryable = true,
        public readonly array $diagnostics = [],
    ) {
        parent::__construct($message);
    }
}
