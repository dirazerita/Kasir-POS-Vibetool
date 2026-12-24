<?php

namespace App\Models;

class Device extends Synced
{
    protected $table = 'devices';

    protected $casts = [
        'last_seen_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];
}
