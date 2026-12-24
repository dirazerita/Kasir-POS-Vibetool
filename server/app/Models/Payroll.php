<?php

namespace App\Models;

class Payroll extends Base
{
    protected $table = 'payrolls';

    protected $casts = [
        'detail' => 'array',
        'paid_on' => \App\Support\Day::class,
    ];
}
