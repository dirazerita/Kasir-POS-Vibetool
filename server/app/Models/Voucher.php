<?php

namespace App\Models;

class Voucher extends Synced
{
    protected $table = 'vouchers';

    protected $casts = [
        'active' => 'boolean',
        'starts_on' => \App\Support\Day::class,
        'ends_on' => \App\Support\Day::class,
    ];
}
