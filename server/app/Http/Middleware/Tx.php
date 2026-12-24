<?php

namespace App\Http\Middleware;

use App\Support\Ctx;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Setiap perubahan lewat kantor berjalan dalam satu transaksi: jadi semua atau tidak sama sekali. */
class Tx
{
    public function handle(Request $r, Closure $next)
    {
        if ($r->isMethodSafe()) {
            return $next($r);
        }
        DB::beginTransaction();
        Ctx::clearRev();
        try {
            $res = $next($r);
            // Laravel mengubah pengecualian menjadi jawaban di dalam pipa, jadi statusnya yang diperiksa.
            $res->getStatusCode() >= 400 ? DB::rollBack() : DB::commit();

            return $res;
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        } finally {
            Ctx::clearRev();
        }
    }
}
