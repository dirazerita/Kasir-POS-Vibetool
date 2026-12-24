<?php

namespace App\Models;

class Purchase extends Base
{
    protected $table = 'purchases';

    protected $casts = [
        'items' => 'array',
        'date' => \App\Support\Day::class,
        'due_date' => \App\Support\Day::class,
    ];
}
