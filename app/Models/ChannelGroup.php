<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\PostingChannel;
use Illuminate\Database\Eloquent\Model;

class ChannelGroup extends Model
{
    use \Illuminate\Database\Eloquent\Factories\HasFactory;

    public $timestamps = false;

    protected $fillable = ['group_id', 'city', 'channel'];

    protected $casts = [
        'group_id' => 'integer',
        'city' => 'integer',
        'channel' => PostingChannel::class,
    ];
}
