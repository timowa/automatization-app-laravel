<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OkAccount extends Model
{
    protected $fillable = ['agent_id', 'profile_id', 'access_token', 'refresh_token', 'expires_at', 'denied_actions'];

    protected $hidden = ['access_token', 'refresh_token'];

    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'refresh_token' => 'encrypted',
            'expires_at' => 'datetime',
            'denied_actions' => 'array',
        ];
    }
}
