<?php

namespace App\Models;

class Booking extends Synced
{
    protected $table = 'bookings';

    protected $casts = [
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
    ];
}
