<?php

namespace App\Models;

class Shipment extends Base
{
    protected $table = 'shipments';

    protected $casts = [
        'price' => 'integer',
        'data' => 'array',
    ];
}
