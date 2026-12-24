<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class Business extends Model
{
    use HasUuids;

    protected $table = 'businesses';

    protected $guarded = [];

    protected $hidden = ['secrets'];

    protected $casts = ['settings' => 'array', 'secrets' => 'encrypted:array', 'is_demo' => 'boolean'];
}
