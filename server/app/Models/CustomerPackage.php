<?php

namespace App\Models;

class CustomerPackage extends Synced
{
    protected $table = 'customer_packages';

    protected $casts = [
        'expires_on' => \App\Support\Day::class,
    ];
}
