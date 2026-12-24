<?php

namespace App\Models;

class BroadcastItem extends Base
{
    protected $table = 'broadcast_items';

    protected $casts = [
        'attempts' => 'integer',
        'next_at' => 'datetime',
    ];
}
