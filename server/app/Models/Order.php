<?php

namespace App\Models;

class Order extends Synced
{
    protected $table = 'orders';

    protected $casts = [
        'cfg' => 'array', 'discount' => 'array', 'meta' => 'array', 'flags' => 'array',
        'opened_at' => 'datetime', 'sold_at' => 'datetime', 'business_date' => \App\Support\Day::class, 'due_date' => \App\Support\Day::class,
    ];

    public function items()
    {
        return $this->hasMany(OrderItem::class)->orderBy('sort')->orderBy('id');
    }

    public function payments()
    {
        return $this->hasMany(Payment::class)->orderBy('paid_at');
    }

    public function refunds()
    {
        return $this->hasMany(Refund::class);
    }
}
