<?php

namespace App\Models;

class LedgerEntry extends Base
{
    protected $table = 'customer_ledger';

    protected $casts = [
        'due_date' => \App\Support\Day::class,
    ];
}
