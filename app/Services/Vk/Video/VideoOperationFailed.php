<?php

declare(strict_types=1);

namespace App\Services\Vk\Video;

use RuntimeException;

final class VideoOperationFailed extends RuntimeException
{
    public function __construct(public readonly string $reason, public readonly bool $retryable = false)
    {
        parent::__construct($reason);
    }
}
