<?php

namespace App\Models;

class PaymentIntent extends Base
{
    protected $table = 'payment_intents';

    protected $casts = [
        'amount' => 'integer',
        'sandbox' => 'boolean',
        'expires_at' => 'datetime',
        'paid_at' => 'datetime',
    ];
}
