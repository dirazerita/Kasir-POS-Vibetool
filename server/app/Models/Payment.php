<?php

namespace App\Models;

class Payment extends Base
{
    protected $table = 'payments';

    protected $casts = ['paid_at' => 'datetime', 'verified' => 'boolean', 'is_deposit' => 'boolean', 'reversed' => 'boolean', 'business_date' => \App\Support\Day::class];
}
