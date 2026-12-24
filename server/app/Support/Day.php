<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Database\Eloquent\SerializesCastableAttributes;

/** Tanggal tanpa jam, disimpan persis "YYYY-MM-DD" di semua jenis database. */
class Day implements CastsAttributes, SerializesCastableAttributes
{
    public function get($model, string $key, mixed $value, array $attributes): ?CarbonImmutable
    {
        return $value ? CarbonImmutable::parse(substr($value, 0, 10)) : null;
    }

    public function set($model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        try {
            return $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : CarbonImmutable::parse($value)->format('Y-m-d');
        } catch (\Throwable) {
            throw new Fail('Tanggal tidak sah.');
        }
    }

    public function serialize($model, string $key, mixed $value, array $attributes): ?string
    {
        return is_string($value) ? substr($value, 0, 10) : $value?->format('Y-m-d');
    }
}
