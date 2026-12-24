<?php

namespace App\Models;

class Product extends Synced
{
    protected $table = 'products';

    protected $casts = [
        'has_variants' => 'boolean',
        'track_stock' => 'boolean',
        'track_batch' => 'boolean',
        'track_serial' => 'boolean',
        'by_weight' => 'boolean',
        'open_price' => 'boolean',
        'tax_exempt' => 'boolean',
        'favorite' => 'boolean',
        'online' => 'boolean',
        'active' => 'boolean',
        'prices' => 'array',
        'units' => 'array',
        'components' => 'array',
        'modifier_group_ids' => 'array',
        'schedule' => 'array',
        'off_outlets' => 'array',
    ];
}
