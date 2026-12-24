<?php

namespace App\Models;

use App\Support\Ctx;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Dasar semua data milik usaha: dibatasi ke usaha yang sedang aktif. */
abstract class Base extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected $hidden = ['business_id', 'deleted_at'];

    protected static function booted(): void
    {
        static::addGlobalScope('usaha', function (Builder $q) {
            $id = Ctx::id();
            // Tanpa usaha aktif tidak ada data yang boleh terbaca.
            $id ? $q->where($q->getModel()->getTable().'.business_id', $id) : $q->whereRaw('1 = 0');
        });
        static::creating(function (Base $m) {
            $m->business_id = Ctx::business()->id;
        });
    }

    protected function serializeDate(\DateTimeInterface $date): string
    {
        return \Carbon\CarbonImmutable::instance($date)->utc()->format('Y-m-d\TH:i:s\Z');
    }
}
