<?php

namespace App\Models;

use App\Enums\ScenarioType;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Publication extends Model
{
    use HasFactory;

    protected $table = 'publications';

    protected $fillable = [
        'offer_id',
        'scenario', 'channel', 'state', 'reason', 'metadata',
    ];

    protected $casts = [
        'metadata' => 'array',
        'scenario' => ScenarioType::class,
    ];

    public function tasks(): HasMany
    {
        return $this->hasMany(PublicationTask::class)->chaperone('publication');
    }

    public function offer(): BelongsTo
    {
        return $this->belongsTo(Offer::class);
    }
}
