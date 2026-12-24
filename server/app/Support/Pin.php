<?php

namespace App\Support;

use App\Models\User;

/**
 * PIN tidak pernah dikirim atau disimpan apa adanya. Kunci = PBKDF2(PIN, garam).
 * Perangkat menyimpan sha256(kunci) untuk mencocokkan PIN saat offline; server menyimpan kunci terenkripsi
 * untuk memeriksa tanda tangan tiap operasi.
 */
class Pin
{
    public const ROUNDS = 60000;

    public static function key(string $pin, string $salt): string
    {
        return hash_pbkdf2('sha256', $pin, $salt, self::ROUNDS, 64);
    }

    public static function sign(string $key, string $message): string
    {
        return hash_hmac('sha256', $message, $key);
    }

    public static function valid(?User $u, string $message, ?string $proof): bool
    {
        return $u && $u->active && $u->pin_key && is_string($proof) && hash_equals(self::sign($u->pin_key, $message), $proof);
    }

    /** PIN yang terlalu mudah ditebak. */
    public static function weak(string $pin): bool
    {
        return ! preg_match('/^\d{6}$/', $pin)
            || preg_match('/^(\d)\1{5}$/', $pin)
            || str_contains('01234567890', $pin) || str_contains('09876543210', $pin);
    }
}
