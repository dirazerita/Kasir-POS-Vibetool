<?php

namespace App\Models;

class ModifierGroup extends Synced
{
    protected $table = 'modifier_groups';

    protected $casts = [
        'options' => 'array',
    ];
}
