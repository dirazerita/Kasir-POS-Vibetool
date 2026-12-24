<?php

namespace App\Models;

class Webhook extends Base
{
    protected $table = 'webhooks';

    protected $casts = [
        'events' => 'array',
        'active' => 'boolean',
        'secret' => 'encrypted',
    ];

    protected $hidden = ['business_id', 'secret'];
}
