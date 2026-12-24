<?php

namespace App\Models;

class PayProfile extends Base
{
    protected $table = 'pay_profiles';

    protected $casts = [
        'nik_valid' => 'boolean',
        'dtp' => 'boolean',
        'bpjs_kes' => 'boolean',
        'bpjs_tk' => 'boolean',
        'bpjs_jp' => 'boolean',
        'extra_family' => 'integer',
        'start_on' => \App\Support\Day::class,
        'end_on' => \App\Support\Day::class,
        'prev_net' => 'integer',
        'prev_tax' => 'integer',
    ];
}
