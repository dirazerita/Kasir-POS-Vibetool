<?php

namespace App\Models;

class OrderItem extends Base
{
    protected $table = 'order_items';

    protected $casts = [
        'modifiers' => 'array', 'discount' => 'array', 'meta' => 'array', 'tax_exempt' => 'boolean', 'voided' => 'boolean',
        'sent_at' => 'datetime', 'ready_at' => 'datetime',
    ];
}
