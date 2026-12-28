<?php

declare(strict_types=1);

namespace App\Services\Posting;

use App\DTO\OfferChanged;
use App\DTO\PublicationPlan;

interface PublicationPlanner
{
    public function plan(OfferChanged $change, bool $internalOnly): ?PublicationPlan;
}
