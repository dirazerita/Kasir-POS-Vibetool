<?php

namespace App\Models;

class StockMovement extends Base
{
    protected $table = 'stock_movements';

    protected $casts = [
        'moved_at' => 'datetime',
    ];
}
