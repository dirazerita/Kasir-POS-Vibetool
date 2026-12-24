<?php

namespace App\Models;

class PaymentIntent extends Base
{
    protected $table = 'payment_intents';

    protected $casts = [
        'expires_at' => 'datetime',
        'paid_at' => 'datetime',
    ];
}
