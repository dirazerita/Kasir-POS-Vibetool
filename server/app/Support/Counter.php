<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

class Counter
{
    /** Nomor urut yang aman dipakai bersamaan. */
    public static function next(string $name): int
    {
        $key = ['business_id' => Ctx::business()->id, 'name' => $name];

        return DB::transaction(function () use ($key) {
            DB::table('counters')->insertOrIgnore($key + ['value' => 0]);
            DB::table('counters')->where($key)->increment('value');

            return (int) DB::table('counters')->where($key)->value('value');
        });
    }

    public static function doc(string $prefix): string
    {
        $ym = now()->setTimezone(Settings::for()['timezone'])->format('ym');

        return sprintf('%s-%s-%04d', $prefix, $ym, self::next("$prefix-$ym"));
    }
}
