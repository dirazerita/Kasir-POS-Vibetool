<?php

namespace App\Models;

class Outlet extends Synced
{
    protected $table = 'outlets';

    protected $casts = [
        'settings' => 'array',
        'active' => 'boolean',
        'is_franchise' => 'boolean',
        'lat' => 'float',
        'lng' => 'float',
    ];
}
