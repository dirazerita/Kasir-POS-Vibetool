<?php

namespace App\Models;

class Promo extends Synced
{
    protected $table = 'promos';

    protected $casts = [
        'product_ids' => 'array',
        'category_ids' => 'array',
        'outlet_ids' => 'array',
        'tier_ids' => 'array',
        'channels' => 'array',
        'days' => 'array',
        'members_only' => 'boolean',
        'birthday_only' => 'boolean',
        'active' => 'boolean',
        'starts_on' => \App\Support\Day::class,
        'ends_on' => \App\Support\Day::class,
    ];
}
