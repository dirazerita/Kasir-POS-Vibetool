<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class JournalLine extends Model
{
    protected $table = 'journal_lines';

    public $timestamps = false;

    protected $guarded = [];

    public function account()
    {
        return $this->belongsTo(Account::class);
    }
}
