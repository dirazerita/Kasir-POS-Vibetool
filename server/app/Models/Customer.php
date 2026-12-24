<?php

namespace App\Models;

class Customer extends Synced
{
    protected $table = 'customers';

    protected $casts = [
        'birthday' => \App\Support\Day::class,
        'consent_marketing' => 'boolean',
        'tags' => 'array',
        'last_visit_at' => 'datetime',
    ];
}
