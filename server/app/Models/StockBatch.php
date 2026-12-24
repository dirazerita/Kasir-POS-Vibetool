<?php

namespace App\Models;

class StockBatch extends Base
{
    protected $table = 'stock_batches';

    protected $casts = [
        'expires_on' => \App\Support\Day::class,
    ];
}
