<?php

namespace App\Scenarios\Rules;

use App\Enums\OfferStatus;

class DeletedStatusRule extends StatusRule
{
    public function __construct()
    {
        parent::__construct(OfferStatus::DELETED);
    }
}
