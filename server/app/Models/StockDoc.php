<?php

namespace App\Models;

class StockDoc extends Base
{
    protected $table = 'stock_docs';

    protected $casts = [
        'items' => 'array',
        'meta' => 'array',
        'date' => \App\Support\Day::class,
    ];
}
