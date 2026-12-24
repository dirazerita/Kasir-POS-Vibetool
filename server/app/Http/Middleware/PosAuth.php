<?php

namespace App\Http\Middleware;

use App\Models\Business;
use App\Models\Device;
use App\Models\User;
use App\Support\Ctx;
use App\Support\Fail;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Kenali pembawa token: orang, perangkat, atau kunci API. */
class PosAuth
{
    public function handle(Request $r, Closure $next, string ...$kinds)
    {
        Ctx::set(null);
        $raw = (string) $r->bearerToken();
        $t = $raw !== '' ? DB::table('tokens')->where('hash', hash('sha256', $raw))->first() : null;
        if (! $t || ! in_array($t->kind, $kinds, true) || ($t->expires_at && now()->greaterThan($t->expires_at))) {
            return response()->json(['message' => 'Sesi habis. Silakan masuk lagi.', 'code' => 'masuk'], 401);
        }
        Ctx::set(Business::findOrFail($t->business_id));
        if ($t->device_id) {
            $d = Device::find($t->device_id);
            if (! $d || $d->revoked_at) {
                return response()->json(['message' => 'Perangkat ini sudah dicabut oleh pemilik.', 'code' => 'dicabut'], 401);
            }
            Ctx::$device = $d;
        }
        if ($t->kind === 'user') {
            $u = User::with('role')->find($t->user_id);
            if (! $u || ! $u->active) {
                return response()->json(['message' => 'Akun ini tidak aktif.', 'code' => 'masuk'], 401);
            }
            Ctx::$user = $u;
        }
        if ($t->kind === 'api') {
            Ctx::$apiScopes = json_decode($t->scopes ?? '[]', true);
        }
        if (! $t->last_used_at || now()->diffInMinutes($t->last_used_at, true) > 5) {
            DB::table('tokens')->where('id', $t->id)->update(['last_used_at' => now()]);
        }
        $r->attributes->set('token_id', $t->id);

        return $next($r);
    }

    public function terminate(): void
    {
        Ctx::set(null);
    }
}
