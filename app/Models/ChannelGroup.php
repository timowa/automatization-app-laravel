<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\PostingChannel;
use Illuminate\Database\Eloquent\Model;

class ChannelGroup extends Model
{
    use \Illuminate\Database\Eloquent\Factories\HasFactory;

    public $timestamps = false;

    protected $fillable = ['channel', 'group_id', 'city'];

    protected $casts = [
        'channel' => PostingChannel::class,
        'group_id' => 'integer',
        'city' => 'integer',
    ];
}
