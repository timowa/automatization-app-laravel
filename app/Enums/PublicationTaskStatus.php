<?php

namespace App\Enums;

enum PublicationTaskStatus: string
{
    case WAITING = 'waiting';
    case PENDING = 'pending';
    case QUEUED = 'queued';
    case PROCESSING = 'processing';
    case SUCCESS = 'success';
    case FAILED = 'failed';
    case SKIPPED = 'skipped';
    case CANCELLED = 'cancelled';

    public function fulfilled(): bool
    {
        return $this === self::SUCCESS || $this === self::SKIPPED;
    }
}
