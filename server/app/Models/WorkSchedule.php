<?php

namespace App\Models;

class WorkSchedule extends Base
{
    protected $table = 'work_schedules';

    protected $casts = [
        'date' => \App\Support\Day::class,
    ];
}
