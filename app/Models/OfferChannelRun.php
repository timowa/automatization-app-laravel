<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OfferChannelRun extends Model
{
    protected $fillable = ['offer_id', 'channel', 'publication_id', 'scenario', 'state', 'reason', 'plan', 'results', 'enqueued_at'];

    protected $casts = ['plan' => 'array', 'results' => 'array', 'enqueued_at' => 'datetime'];

    public function offer(): BelongsTo
    {
        return $this->belongsTo(Offer::class);
    }
}
