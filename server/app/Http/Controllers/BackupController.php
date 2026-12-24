<?php

namespace App\Http\Controllers;

use App\Services\BackupService;
use App\Support\Audit;
use App\Support\Ctx;
use App\Support\Fail;
use App\Support\Perm;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/** Unduh cadangan dan memulihkannya. */
class BackupController
{
    public function download()
    {
        Perm::need('pengaturan');
        Audit::log('cadangan', 'Mengunduh cadangan data', ['warn' => true]);
        $b = Ctx::business();

        return response()->streamDownload(fn () => Ctx::as($b, fn () => BackupService::write(function (string $s) {
            echo $s;
        })), 'cadangan-'.Str::slug($b->name).'-'.now()->format('Ymd').'.json', ['Content-Type' => 'application/json']);
    }

    /** Hanya Pemilik, karena seluruh data usaha diganti. */
    private static function owner(): void
    {
        Perm::need('pengaturan');
        Ctx::$user?->role?->locked || throw new Fail('Hanya Pemilik yang bisa memulihkan cadangan.', 403);
    }

    private static function source(Request $r): string
    {
        if ($r->filled('snapshot')) {
            return BackupService::snapshotPath((string) $r->input('snapshot'));
        }
        $f = $r->validate(['file' => 'required|file|max:1048576'], ['file.*' => 'Berkas tidak sampai ke server. Mungkin lebih besar dari batas unggah server.'])['file'];

        return $f->getRealPath();
    }

    public function snapshots()
    {
        self::owner();

        return array_reverse(BackupService::snapshots());
    }

    public function check(Request $r)
    {
        self::owner();
        set_time_limit(600);

        return BackupService::check(self::source($r));
    }

    public function restore(Request $r)
    {
        self::owner();
        $d = $r->validate(['password' => 'required|string', 'name' => 'required|string']);
        $key = 'pulihkan|'.Ctx::$user->id;
        RateLimiter::tooManyAttempts($key, 5) && throw new Fail('Terlalu banyak percobaan. Coba lagi beberapa menit lagi.', 429);
        if (! Hash::check($d['password'], (string) Ctx::$user->password)) {
            RateLimiter::hit($key, 600);
            throw new Fail('Kata sandi salah. Tidak ada yang diubah.');
        }
        trim($d['name']) === Ctx::business()->name || throw new Fail('Nama usaha yang diketik tidak sama. Tidak ada yang diubah.');
        set_time_limit(1800);
        ignore_user_abort(true);
        $path = self::source($r);
        BackupService::check($path);
        $snap = BackupService::snapshot();
        try {
            return BackupService::restore($path) + ['snapshot' => $snap];
        } catch (\Illuminate\Database\QueryException $e) {
            report($e);
            throw new Fail('Berkas cadangan bentrok dengan data lain di server. Tidak ada yang diubah.');
        }
    }
}
