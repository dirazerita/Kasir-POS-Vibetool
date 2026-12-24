<?php

namespace App\Support;

use App\Models\Business;
use App\Models\Device;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Siapa yang sedang bekerja: usaha, orang, perangkat. Semua query model dibatasi ke usaha ini. */
class Ctx
{
    private static ?Business $business = null;

    public static ?User $user = null;

    public static ?Device $device = null;

    public static ?array $apiScopes = null;

    private static ?int $txRev = null;

    public static function set(?Business $b, ?User $u = null, ?Device $d = null): void
    {
        self::$business = $b;
        self::$user = $u;
        self::$device = $d;
        self::$apiScopes = null;
        self::$txRev = null;
    }

    public static function business(): Business
    {
        return self::$business ?? throw new \LogicException('Usaha belum ditentukan');
    }

    public static function id(): ?string
    {
        return self::$business?->id;
    }

    public static function clearRev(): void
    {
        self::$txRev = null;
    }

    /**
     * Nomor revisi berikutnya. Baris usaha terkunci sampai transaksi selesai, jadi revisi yang lebih kecil
     * tidak pernah muncul belakangan. Satu transaksi memakai satu nomor.
     */
    public static function nextRev(string $businessId): int
    {
        if (DB::transactionLevel() > 0 && self::$txRev !== null && $businessId === self::id()) {
            return self::$txRev;
        }
        DB::table('businesses')->where('id', $businessId)->increment('rev');
        $rev = (int) DB::table('businesses')->where('id', $businessId)->value('rev');
        if (DB::transactionLevel() > 0 && $businessId === self::id()) {
            self::$txRev = $rev;
        }

        return $rev;
    }

    /** Jalankan pekerjaan untuk usaha lain (penjadwal, webhook), lalu kembalikan keadaan semula. */
    public static function as(Business $b, callable $fn, ?User $u = null): mixed
    {
        $old = [self::$business, self::$user, self::$device, self::$apiScopes];
        self::set($b, $u);
        try {
            return $fn();
        } finally {
            [self::$business, self::$user, self::$device, self::$apiScopes] = $old;
            self::$txRev = null;
        }
    }
}
