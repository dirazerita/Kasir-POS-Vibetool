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
        'consent_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        parent::booted();
        // Izin promosi dicatat kapan diberikan, supaya bisa ditunjukkan bila pelanggan bertanya.
        static::saving(function (Customer $c) {
            if ($c->isDirty('consent_marketing')) {
                $c->consent_at = $c->consent_marketing ? now() : null;
                $c->isDirty('consent_from') || $c->consent_from = $c->consent_marketing ? (\App\Support\Ctx::$user?->name ?? 'aplikasi') : null;
            }
        });
    }
}
