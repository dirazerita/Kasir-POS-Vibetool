<?php

namespace App\Models;

class Refund extends Synced
{
    protected $table = 'refunds';

    protected $casts = [
        'items' => 'array',
        'payouts' => 'array',
        'refunded_at' => 'datetime',
        'business_date' => \App\Support\Day::class,
    ];
}
