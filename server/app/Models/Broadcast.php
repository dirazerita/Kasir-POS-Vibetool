<?php

namespace App\Models;

class Broadcast extends Base
{
    protected $table = 'broadcasts';

    protected $casts = [
        'params' => 'array',
        'audience' => 'array',
        'start_at' => 'datetime',
    ];
}
