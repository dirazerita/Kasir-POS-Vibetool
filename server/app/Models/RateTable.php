<?php

namespace App\Models;

class RateTable extends Base
{
    protected $table = 'rate_tables';

    protected $casts = [
        'effective_on' => \App\Support\Day::class,
        'data' => 'array',
    ];
}
