<?php

namespace App\Models;

class GiftCard extends Base
{
    protected $table = 'gift_cards';

    protected $casts = [
        'active' => 'boolean',
        'expires_on' => \App\Support\Day::class,
    ];
}
