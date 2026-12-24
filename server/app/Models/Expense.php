<?php

namespace App\Models;

class Expense extends Base
{
    protected $table = 'expenses';

    protected $casts = [
        'date' => \App\Support\Day::class,
    ];
}
