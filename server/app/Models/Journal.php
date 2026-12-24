<?php

namespace App\Models;

class Journal extends Base
{
    protected $table = 'journals';

    protected $casts = ['date' => \App\Support\Day::class];

    public function lines()
    {
        return $this->hasMany(JournalLine::class);
    }
}
