<?php

namespace App\Models;

class Account extends Base
{
    protected $table = 'accounts';

    protected $casts = [
        'system' => 'boolean',
    ];
}
