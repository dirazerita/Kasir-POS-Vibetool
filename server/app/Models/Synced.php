<?php

namespace App\Models;

use App\Support\Ctx;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Data yang ditarik perangkat; setiap perubahan menaikkan nomor revisi. */
abstract class Synced extends Base
{
    use SoftDeletes;

    protected static function booted(): void
    {
        parent::booted();
        static::saving(function (Synced $m) {
            if (! $m->exists || $m->isDirty()) {
                $m->rev = Ctx::nextRev($m->business_id ?? Ctx::business()->id);
            }
        });
        static::deleted(function (Synced $m) {
            $m->newQueryWithoutScopes()->whereKey($m->getKey())->update(['rev' => Ctx::nextRev($m->business_id)]);
        });
    }
}
