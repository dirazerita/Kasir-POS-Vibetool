<?php

namespace App\Models;

class Shift extends Synced
{
    protected $table = 'shifts';

    protected $casts = [
        'opened_at' => 'datetime',
        'closed_at' => 'datetime',
        'denominations' => 'array',
        'summary' => 'array',
    ];
}
