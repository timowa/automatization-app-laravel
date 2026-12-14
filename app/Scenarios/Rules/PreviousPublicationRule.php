<?php

namespace App\Scenarios\Rules;

use App\DTO\OfferChanged;
use App\Models\Publication;
use App\Scenarios\ScenarioRule;

class PreviousPublicationRule extends ScenarioRule
{
    public function passes(OfferChanged $offerChanged): bool
    {
        if ($offerChanged->previous === null) {
            return false;
        }

        return Publication::where('channel', 'vk')->whereNotNull('scenario')->whereHas('offer', function ($query) use ($offerChanged): void {
            $query->where('code', $offerChanged->current->code);
        })->exists();
    }
}
