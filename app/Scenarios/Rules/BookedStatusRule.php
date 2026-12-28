<?php

namespace App\Scenarios\Rules;

use App\Enums\OfferStatus;

class BookedStatusRule extends StatusRule
{
    public function __construct()
    {
        parent::__construct(OfferStatus::BOOKED);
    }
}
