<?php

namespace App\Models;

class Supplier extends Synced
{
    protected $table = 'suppliers';

    protected $casts = [
        'is_consignor' => 'boolean',
    ];
}
