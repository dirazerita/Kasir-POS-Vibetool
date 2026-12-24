<?php

namespace App\Models;

class Attendance extends Base
{
    protected $table = 'attendances';

    protected $casts = [
        'in_at' => 'datetime',
        'out_at' => 'datetime',
        'in_meta' => 'array',
        'out_meta' => 'array',
    ];
}
