<?php

namespace App\Models;

class PpobTx extends Base
{
    protected $table = 'ppob_tx';

    protected $casts = [
        'price' => 'integer',
        'cost' => 'integer',
        'data' => 'array',
        'attempts' => 'integer',
        'next_at' => 'datetime',
    ];
}
