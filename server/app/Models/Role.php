<?php

namespace App\Models;

class Role extends Synced
{
    protected $table = 'roles';

    protected $casts = [
        'permissions' => 'array',
        'locked' => 'boolean',
    ];
}
