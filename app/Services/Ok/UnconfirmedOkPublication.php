<?php

declare(strict_types=1);

namespace App\Services\Ok;

use RuntimeException;

final class UnconfirmedOkPublication extends RuntimeException
{
    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct('OK did not confirm the publication.', previous: $previous);
    }
}
