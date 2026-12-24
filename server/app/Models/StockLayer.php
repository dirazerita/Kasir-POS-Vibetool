<?php

namespace App\Models;

class StockLayer extends Base
{
    protected $table = 'stock_layers';

    protected $casts = [
        'qty_m' => 'integer',
        'unit_cost' => 'integer',
        'received_at' => 'datetime',
    ];
}
