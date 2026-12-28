<?php

namespace App\Scenarios\Rules;

use App\Enums\OfferStatus;

class DelayedStatusRule extends StatusRule
{
    public function __construct()
    {
        parent::__construct(OfferStatus::DELAYED);
    }
}
