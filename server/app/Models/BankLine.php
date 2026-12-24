<?php

namespace App\Models;

class BankLine extends Base
{
    protected $table = 'bank_lines';

    protected $casts = [
        'date' => \App\Support\Day::class,
    ];
}
