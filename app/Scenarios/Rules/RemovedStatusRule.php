<?php

namespace App\Scenarios\Rules;

use App\Enums\OfferStatus;

class RemovedStatusRule extends StatusRule
{
    public function __construct()
    {
        parent::__construct(OfferStatus::REMOVED);
    }
}
