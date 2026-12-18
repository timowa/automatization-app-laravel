<?php

namespace App\Models;

use App\Enums\PublicationTaskStatus;
use App\Enums\PublicationTaskType;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;

class PublicationTask extends Model
{
    use HasFactory;

    protected $table = 'publication_tasks';

    protected $fillable = [
        'publication_id',
        'type',
        'status',
        'error',
        'external_id',
        'dependent_task_id', 'action_key', 'operation', 'destination', 'idempotency_key', 'result',
    ];

    protected $casts = [
        'result' => 'array',
        'type' => PublicationTaskType::class,
        'status' => PublicationTaskStatus::class,
    ];

    public static function hasUnconfirmedResult(?array $result): bool
    {
        return ($result['unconfirmed'] ?? false)
            || in_array(null, $result['vk_creation'] ?? [], true)
            || in_array(null, $result['vk_reposts'] ?? [], true);
    }

    public function publication(): BelongsTo
    {
        return $this->belongsTo(Publication::class);
    }

    public function offer(): HasOneThrough
    {
        return $this->hasOneThrough(
            Offer::class,
            Publication::class,
            'id',
            'id',
            'publication_id',
            'offer_id',
        );
    }

    public function parentTask(): BelongsTo
    {
        return $this->belongsTo(PublicationTask::class, 'dependent_task_id', 'id');
    }
}
