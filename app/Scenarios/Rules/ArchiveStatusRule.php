<?php

namespace App\Scenarios\Rules;

use App\Enums\OfferStatus;

class ArchiveStatusRule extends StatusRule
{
    public function __construct()
    {
        parent::__construct(OfferStatus::ARCHIVE);
    }
}
