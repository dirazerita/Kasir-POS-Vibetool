<?php

namespace App\Http\Controllers;

use App\Services\Ledger;
use App\Services\SyncService;
use App\Support\Ctx;
use App\Support\Fail;
use App\Support\Settings;
use Illuminate\Http\Request;

class SyncController
{
    public function push(Request $r)
    {
        $d = $r->validate(['ops' => 'required|array|max:50']);

        return ['results' => SyncService::push(Ctx::$device, $d['ops']), 'server_time' => now()->toIso8601ZuluString()];
    }

    public function pull(Request $r)
    {
        Ctx::$device->newQuery()->whereKey(Ctx::$device->id)->toBase()->update(['last_seen_at' => now()]);
        $b = Ctx::business();
        $o = \App\Models\Outlet::find(Ctx::$device->outlet_id);

        return SyncService::pull(Ctx::$device, (array) $r->input('cursors', [])) + [
            'settings' => Settings::for($o), 'business' => ['id' => $b->id, 'name' => $b->name, 'slug' => $b->slug, 'type' => $b->type, 'is_demo' => $b->is_demo], 'epoch' => $b->epoch] + ((int) $r->input('epoch') !== $b->epoch ? ['outlets' => AuthController::me()['outlets']] : []) + [
            'lan' => ['key' => self::lanKey(), 'hub' => \App\Models\Device::where('outlet_id', Ctx::$device->outlet_id)->whereNull('revoked_at')->whereNotNull('lan_addr')->orderByDesc('updated_at')->value('lan_addr')],
            'device' => Ctx::$device->only(['id', 'name', 'code', 'mode', 'outlet_id']), 'server_time' => now()->toIso8601ZuluString()];
    }

    /** Kunci pesan antarperangkat di jaringan lokal outlet ini. Berganti begitu ada perangkat yang dicabut. */
    private static function lanKey(): string
    {
        $o = Ctx::$device->outlet_id;

        return hash_hmac('sha256', "lan|$o|".\App\Models\Device::where('outlet_id', $o)->whereNotNull('revoked_at')->count(), (string) config('app.key'));
    }

    /** Perangkat ini menjadi (atau berhenti menjadi) penghubung jaringan lokal. */
    public function lan(Request $r)
    {
        $a = $r->input('addr');
        $a === null || (is_string($a) && preg_match('/^(10\.\d{1,3}|192\.168|172\.(1[6-9]|2\d|3[01])|169\.254)\.\d{1,3}\.\d{1,3}:\d{4,5}$/', $a)) || throw new Fail('Alamat jaringan lokal tidak dikenali.');
        $a && \App\Models\Device::where('outlet_id', Ctx::$device->outlet_id)->update(['lan_addr' => null]);
        Ctx::$device->update(['lan_addr' => $a]);

        return ['ok' => true];
    }

    /** Cek voucher, kartu hadiah, dan saldo sebelum dipakai. */
    public function check(Request $r)
    {
        $d = $r->validate(['kind' => 'required|in:voucher,kartu_hadiah,pelanggan', 'code' => 'required|string|max:60', 'net' => 'nullable|integer', 'customer_id' => 'nullable|uuid']);
        if ($d['kind'] === 'voucher') {
            $v = Ledger::voucher($d['code'], (int) ($d['net'] ?? 0), $d['customer_id'] ?? null, Settings::today());

            return ['code' => $v['voucher']->code, 'name' => $v['voucher']->name, 'amount' => $v['amount']];
        }
        if ($d['kind'] === 'pelanggan') {
            return \App\Models\Customer::findOrFail($d['code'])->only(['id', 'name', 'points', 'store_credit', 'debt', 'credit_limit']);
        }
        $g = \App\Models\GiftCard::where('code', strtoupper(trim($d['code'])))->where('active', true)->first() ?? throw new \App\Support\Fail('Kartu hadiah tidak ditemukan.');

        return ['code' => $g->code, 'balance' => $g->balance, 'expires_on' => $g->expires_on?->toDateString()];
    }
}
