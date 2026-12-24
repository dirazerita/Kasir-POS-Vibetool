<?php

namespace App\Http\Controllers;

use App\Models\Business;
use App\Models\Device;
use App\Models\Outlet;
use App\Models\Role;
use App\Models\User;
use App\Services\Books;
use App\Services\DemoData;
use App\Support\Audit;
use App\Support\Ctx;
use App\Support\Fail;
use App\Support\Perm;
use App\Support\Pin;
use App\Support\Settings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class AuthController
{
    private static function token(string $kind, array $o = []): string
    {
        $raw = Str::random(48);
        DB::table('tokens')->insert($o + ['business_id' => Ctx::id(), 'kind' => $kind, 'hash' => hash('sha256', $raw), 'created_at' => now(), 'updated_at' => now()]);

        return $raw;
    }

    public static function me(?User $u = null): array
    {
        $u ??= Ctx::$user;
        $b = Ctx::business();

        return ['user' => $u ? ['id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'role' => $u->role?->name, 'permissions' => $u->role?->permissions ?? [], 'outlet_ids' => $u->outlet_ids, 'has_pin' => (bool) $u->pin_key] : null,
            'business' => ['id' => $b->id, 'name' => $b->name, 'slug' => $b->slug, 'type' => $b->type, 'is_demo' => $b->is_demo, 'settings' => Settings::for()],
            'device' => Ctx::$device?->only(['id', 'name', 'code', 'mode', 'outlet_id']),
            'outlets' => Outlet::where('active', true)->orderBy('created_at')->get()->map(fn ($o) => $o->toArray() + ['effective' => Settings::for($o)]),
            'server_time' => now()->toIso8601ZuluString()];
    }

    /** Buat usaha baru lengkap dengan peran, outlet, akun buku besar, dan pemiliknya. */
    public static function build(array $d, bool $demo = false): User
    {
        $b = Business::create(['name' => $d['business'], 'slug' => Str::slug($d['business']).'-'.strtolower(Str::random(5)), 'type' => $d['type'] ?? 'toko', 'is_demo' => $demo, 'settings' => $d['settings'] ?? []]);
        Ctx::set($b);
        $roles = [];
        foreach (Perm::defaults() as $n => $p) {
            $roles[$n] = Role::create(['name' => $n, 'permissions' => $p, 'locked' => $n === 'Pemilik']);
        }
        Outlet::create(['name' => $d['outlet'] ?? 'Outlet utama', 'code' => 'A']);
        Books::seedChart();
        $u = new User(['role_id' => $roles['Pemilik']->id, 'name' => $d['name'], 'email' => isset($d['email']) ? strtolower($d['email']) : null, 'password' => $d['password'] ?? null]);
        if (! empty($d['pin'])) {
            $u->setPin($d['pin']);
        }
        $u->save();

        return $u->load('role');
    }

    public function register(Request $r)
    {
        config('pos.allow_register') || throw new Fail('Pendaftaran usaha baru ditutup di server ini.', 403);
        $d = $r->validate(['business' => 'required|string|max:80', 'type' => 'required|in:toko,resto,jasa', 'name' => 'required|string|max:80', 'email' => 'required|email|max:150|unique:users,email',
            'password' => 'required|string|min:8|max:100', 'pin' => 'required|digits:6', 'outlet' => 'nullable|string|max:80']);
        Pin::weak($d['pin']) && throw new Fail('PIN terlalu mudah ditebak. Hindari angka kembar atau berurutan.');
        $u = DB::transaction(function () use ($d) {
            $u = self::build($d);
            if ($d['type'] === 'resto') {
                Ctx::business()->update(['settings' => ['tax_type' => 'none', 'service_channels' => ['dinein']]]);
            }

            return $u;
        });
        Ctx::$user = $u;

        return ['token' => self::token('user', ['user_id' => $u->id, 'expires_at' => now()->addDays(30)])] + self::me();
    }

    /** Usaha contoh yang terpisah untuk tiap pengunjung, dihapus sendiri setelah 3 hari. */
    public function demo(Request $r)
    {
        config('pos.allow_demo') || throw new Fail('Mode demo dimatikan di server ini.', 403);
        $u = DB::transaction(fn () => DemoData::make(in_array($r->input('type'), ['toko', 'resto', 'jasa'], true) ? $r->input('type') : 'resto'));
        Ctx::$user = $u;
        $dev = Device::create(['outlet_id' => Outlet::first()->id, 'name' => 'Perangkat demo', 'code' => 'D1']);
        Ctx::$device = $dev;

        return ['token' => self::token('user', ['user_id' => $u->id, 'device_id' => $dev->id, 'expires_at' => now()->addDays(3)]), 'device_token' => self::token('device', ['device_id' => $dev->id]), 'demo_pin' => DemoData::PIN] + self::me();
    }

    public function login(Request $r)
    {
        $d = $r->validate(['email' => 'required|string', 'password' => 'required|string']);
        $u = User::withoutGlobalScopes()->whereNull('deleted_at')->where('email', strtolower($d['email']))->first();
        // Bandingkan dengan sandi palsu juga, supaya lamanya jawaban tidak membocorkan email yang terdaftar.
        $ok = Hash::check($d['password'], $u?->password ?? '$2y$12$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG');
        if (! $u || ! $u->password || ! $ok || ! $u->active) {
            throw new Fail('Email atau kata sandi salah.', 401);
        }
        Ctx::set(Business::find($u->business_id));
        Ctx::$user = $u->load('role');

        return ['token' => self::token('user', ['user_id' => $u->id, 'expires_at' => now()->addDays(30)])] + self::me();
    }

    public function logout(Request $r)
    {
        DB::table('tokens')->where('id', $r->attributes->get('token_id'))->delete();

        return ['ok' => true];
    }

    // ------------------------------------------------------------------ perangkat

    private static function newDevice(string $outletId, string $name, string $mode): array
    {
        $n = 1;
        while (Device::withTrashed()->where('code', "K$n")->exists()) {
            $n++;
        }
        $d = Device::create(['outlet_id' => $outletId, 'name' => mb_substr($name ?: "Kasir $n", 0, 60), 'code' => "K$n", 'mode' => $mode]);
        Audit::log('perangkat', "Perangkat {$d->name} ({$d->code}) didaftarkan", ['outlet_id' => $outletId, 'subject_type' => 'device', 'subject_id' => $d->id]);
        Ctx::$device = $d;

        return ['device_token' => self::token('device', ['device_id' => $d->id])] + self::me();
    }

    /** Jadikan perangkat ini kasir (oleh orang yang sudah masuk dan punya hak pengaturan). */
    public function registerDevice(Request $r)
    {
        Perm::need('pengaturan');
        $o = Perm::outlet($r->input('outlet_id'));
        $res = self::newDevice($o->id, (string) $r->input('name'), 'kasir');
        DB::table('tokens')->where('id', $r->attributes->get('token_id'))->update(['device_id' => Ctx::$device->id]);

        return $res;
    }

    /** Kode sekali pakai 1 jam supaya pemilik tidak perlu mengetik sandinya di tablet kasir. */
    public function invite(Request $r)
    {
        Perm::need('pengaturan');
        $o = Perm::outlet($r->input('outlet_id'));
        $code = strtoupper(Str::random(4)).random_int(1000, 9999);
        DB::table('tokens')->insert(['business_id' => Ctx::id(), 'kind' => 'undang', 'hash' => hash('sha256', 'undang'.$code), 'name' => mb_substr((string) $r->input('name'), 0, 60), 'scopes' => json_encode(['outlet_id' => $o->id, 'mode' => $r->input('mode', 'kasir')]), 'expires_at' => now()->addHour(), 'created_at' => now(), 'updated_at' => now()]);

        return ['code' => $code];
    }

    public function activate(Request $r)
    {
        $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $r->input('code')));

        return DB::transaction(function () use ($code) {
            $t = DB::table('tokens')->where('kind', 'undang')->where('hash', hash('sha256', 'undang'.$code))->lockForUpdate()->first();
            if (! $t || now()->greaterThan($t->expires_at)) {
                throw new Fail('Kode salah atau sudah kedaluwarsa.', 401);
            }
            DB::table('tokens')->where('id', $t->id)->delete();
            Ctx::set(Business::find($t->business_id));
            $s = json_decode($t->scopes, true);

            return self::newDevice($s['outlet_id'], (string) $t->name, $s['mode'] ?? 'kasir');
        });
    }

    /** PIN tidak dikirim: perangkat membuktikan dengan tanda tangan kunci PIN. */
    public function pin(Request $r)
    {
        $d = $r->validate(['user_id' => 'required|uuid', 'at' => 'required|integer', 'proof' => 'required|string']);
        $dev = Ctx::$device;
        $u = User::with('role')->find($d['user_id']);
        if (abs(now()->getTimestamp() - $d['at']) > 600 || ! Pin::valid($u, "masuk|{$dev->id}|{$d['at']}", $d['proof'])) {
            throw new Fail('PIN salah.', 401);
        }
        $u->allows_outlet($dev->outlet_id) || throw new Fail('Anda tidak terdaftar di outlet ini.', 403);
        Ctx::$user = $u;

        return ['token' => self::token('user', ['user_id' => $u->id, 'device_id' => $dev->id, 'expires_at' => now()->addHours(16)])] + self::me();
    }

    public function whoami()
    {
        return self::me();
    }

    /** Ganti PIN sendiri. */
    public function setPin(Request $r)
    {
        $d = $r->validate(['pin' => 'required|digits:6', 'password' => 'nullable|string']);
        $u = Ctx::$user;
        if ($u->pin_key && $u->password && ! Hash::check((string) ($d['password'] ?? ''), $u->password)) {
            throw new Fail('Kata sandi salah.');
        }
        Pin::weak($d['pin']) && throw new Fail('PIN terlalu mudah ditebak. Hindari angka kembar atau berurutan.');
        $u->setPin($d['pin']);
        $u->save();
        Audit::log('pin', "{$u->name} mengganti PIN");

        return ['ok' => true];
    }

    public function setPassword(Request $r)
    {
        $d = $r->validate(['old' => 'required|string', 'password' => 'required|string|min:8|max:100']);
        $u = Ctx::$user;
        Hash::check($d['old'], (string) $u->password) || throw new Fail('Kata sandi lama salah.');
        $u->update(['password' => $d['password']]);
        DB::table('tokens')->where('user_id', $u->id)->where('id', '!=', $r->attributes->get('token_id'))->delete();
        Audit::log('sandi', "{$u->name} mengganti kata sandi");

        return ['ok' => true];
    }
}
