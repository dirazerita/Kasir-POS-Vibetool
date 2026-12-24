<?php

namespace App\Support;

class Phone
{
    /** 0812.. / +62 812.. / 62812.. menjadi 62812..; nomor luar negeri dengan + tetap apa adanya. */
    public static function norm(?string $p): ?string
    {
        $p = trim((string) $p);
        if ($p === '') {
            return null;
        }
        $plus = str_starts_with($p, '+');
        $d = preg_replace('/\D/', '', $p);
        if (! $plus && str_starts_with($d, '0')) {
            $d = '62'.substr($d, 1);
        } elseif (! $plus && str_starts_with($d, '8')) {
            $d = '62'.$d;
        }

        return mb_substr($d, 0, 20) ?: null;
    }
}
