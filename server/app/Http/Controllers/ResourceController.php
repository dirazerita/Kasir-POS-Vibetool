<?php

namespace App\Http\Controllers;

use App\Models as M;
use App\Services\Books;
use App\Support\Audit;
use App\Support\Ctx;
use App\Support\Fail;
use App\Support\Perm;
use App\Support\Phone;
use App\Support\Pin;
use App\Support\Settings;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** Tambah, ubah, hapus untuk data induk. Tiap sumber data punya daftar kolom, aturan, dan haknya sendiri. */
class ResourceController
{
    /** @return array{0:class-string,1:string[],2:string[],3:array<string,mixed>} model, hak baca, hak ubah, aturan */
    private static function def(string $name): array
    {
        $day = 'nullable|date_format:Y-m-d';
        $money = 'nullable|integer|min:0|max:3000000000';
        $qty = 'nullable|integer|min:0|max:100000000000';
        $bp = 'nullable|integer|min:0|max:10000';
        $hm = ['nullable', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'];
        $defs = [
            'products' => [M\Product::class, ['produk.lihat'], ['produk.ubah'], [
                'parent_id' => 'ref:Product', 'category_id' => 'ref:Category', 'name' => 'required|string|max:150', 'variant_name' => 'nullable|string|max:80', 'sku' => 'nullable|string|max:60', 'barcode' => 'nullable|string|max:60',
                'type' => 'nullable|in:barang,jasa,bahan,paket,sewa,ppob', 'price' => $money, 'cost' => $money, 'unit' => 'nullable|string|max:20', 'has_variants' => 'boolean', 'track_stock' => 'boolean', 'track_batch' => 'boolean', 'track_serial' => 'boolean',
                'by_weight' => 'boolean', 'open_price' => 'boolean', 'tax_exempt' => 'boolean', 'favorite' => 'boolean', 'online' => 'boolean', 'active' => 'boolean', 'min_stock_m' => $qty, 'prices' => 'nullable|array|max:200', 'units' => 'nullable|array|max:20',
                'components' => 'nullable|array|max:100', 'modifier_group_ids' => 'nullable|array|max:20', 'schedule' => 'nullable|array', 'off_outlets' => 'nullable|array', 'station_id' => 'ref:Station', 'course' => 'nullable|integer|min:0|max:9', 'duration_min' => 'nullable|integer|min:0|max:100000',
                'warranty_days' => 'nullable|integer|min:0|max:10000', 'commission_bp' => $bp, 'commission_amount' => $money, 'consignor_id' => 'ref:Supplier', 'package_uses' => 'nullable|integer|min:0|max:10000', 'allergens' => 'nullable|string|max:200',
                'weight_g' => 'nullable|integer|min:0|max:1000000', 'ppob_sku' => 'nullable|string|max:60|regex:/^[A-Za-z0-9_.\-]+$/', 'ppob_kind' => 'nullable|in:prabayar,pascabayar', 'image' => 'nullable|string|max:250', 'description' => 'nullable|string|max:1000']],
            'categories' => [M\Category::class, ['produk.lihat'], ['produk.ubah'], ['name' => 'required|string|max:80', 'color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'], 'sort' => 'nullable|integer', 'station_id' => 'ref:Station']],
            'stations' => [M\Station::class, ['produk.lihat'], ['produk.ubah'], ['name' => 'required|string|max:60', 'late_minutes' => 'nullable|integer|min:1|max:600']],
            'price_levels' => [M\PriceLevel::class, ['produk.lihat'], ['produk.ubah'], ['name' => 'required|string|max:60', 'channel' => 'nullable|string|max:20', 'channel_fee_bp' => $bp]],
            'modifier_groups' => [M\ModifierGroup::class, ['produk.lihat'], ['produk.ubah'], ['name' => 'required|string|max:80', 'min_select' => 'nullable|integer|min:0|max:50', 'max_select' => 'nullable|integer|min:1|max:50', 'options' => 'required|array|min:1|max:60']],
            'suppliers' => [M\Supplier::class, ['stok.beli', 'stok.lihat'], ['stok.beli'], ['name' => 'required|string|max:120', 'phone' => 'nullable|string|max:30', 'email' => 'nullable|email|max:150', 'address' => 'nullable|string|max:250', 'term_days' => 'nullable|integer|min:0|max:365', 'is_consignor' => 'boolean', 'note' => 'nullable|string|max:250']],
            'customers' => [M\Customer::class, ['pelanggan.lihat'], ['pelanggan.ubah'], ['name' => 'required|string|max:120', 'phone' => 'nullable|string|max:30', 'email' => 'nullable|email|max:150', 'birthday' => $day, 'address' => 'nullable|string|max:250', 'member_no' => 'nullable|string|max:40',
                'tier_id' => 'ref:CustomerTier', 'price_level_id' => 'ref:PriceLevel', 'credit_limit' => $money, 'consent_marketing' => 'boolean', 'tags' => 'nullable|array|max:20', 'note' => 'nullable|string|max:250']],
            'customer_tiers' => [M\CustomerTier::class, ['pelanggan.lihat'], ['promo.ubah'], ['name' => 'required|string|max:60', 'min_spend' => $money, 'point_multiplier_bp' => 'nullable|integer|min:0|max:100000']],
            'promos' => [M\Promo::class, ['produk.lihat'], ['promo.ubah'], ['name' => 'required|string|max:100', 'type' => 'required|in:persen,nominal,harga,beli_gratis', 'value' => $money, 'max_discount' => $money, 'min_total' => $money, 'min_qty_m' => $qty, 'free_qty_m' => $qty,
                'product_ids' => 'nullable|array', 'category_ids' => 'nullable|array', 'outlet_ids' => 'nullable|array', 'tier_ids' => 'nullable|array', 'channels' => 'nullable|array', 'members_only' => 'boolean', 'birthday_only' => 'boolean',
                'starts_on' => $day, 'ends_on' => $day, 'days' => 'nullable|array', 'time_from' => $hm, 'time_to' => $hm, 'active' => 'boolean']],
            'vouchers' => [M\Voucher::class, ['promo.ubah'], ['promo.ubah'], ['code' => 'required|string|max:40', 'name' => 'required|string|max:100', 'type' => 'required|in:persen,nominal', 'value' => 'required|integer|min:1|max:1000000000', 'max_discount' => $money, 'min_total' => $money, 'quota' => 'nullable|integer|min:0|max:1000000',
                'customer_id' => 'ref:Customer', 'starts_on' => $day, 'ends_on' => $day, 'active' => 'boolean']],
            'dining_tables' => [M\DiningTable::class, ['meja', 'pengaturan'], ['pengaturan', 'produk.ubah'], ['outlet_id' => 'required|ref:Outlet', 'area' => 'nullable|string|max:60', 'name' => 'required|string|max:40', 'seats' => 'nullable|integer|min:1|max:100', 'x' => 'nullable|integer|min:0|max:2000', 'y' => 'nullable|integer|min:0|max:2000', 'shape' => 'nullable|in:kotak,bulat', 'time_limit_min' => 'nullable|integer|min:0|max:1440']],
            'bookings' => [M\Booking::class, ['meja', 'kasir.jual'], ['meja', 'kasir.jual'], ['outlet_id' => 'required|ref:Outlet', 'kind' => 'nullable|in:meja,janji', 'customer_id' => 'ref:Customer', 'name' => 'required|string|max:100', 'phone' => 'nullable|string|max:30', 'table_id' => 'ref:DiningTable', 'product_id' => 'ref:Product', 'staff_id' => 'ref:User',
                'pax' => 'nullable|integer|min:1|max:500', 'starts_at' => 'required|date', 'ends_at' => 'nullable|date', 'status' => 'nullable|in:baru,dikonfirmasi,datang,selesai,batal,tidak_datang', 'note' => 'nullable|string|max:250']],
            'roles' => [M\Role::class, ['karyawan.ubah'], ['pengaturan'], ['name' => 'required|string|max:60', 'permissions' => 'required|array']],
            'users' => [M\User::class, ['karyawan.ubah'], ['karyawan.ubah'], ['role_id' => 'required|ref:Role', 'name' => 'required|string|max:100', 'email' => 'nullable|email|max:150', 'phone' => 'nullable|string|max:30', 'outlet_ids' => 'nullable|array', 'active' => 'boolean',
                'commission_bp' => $bp, 'pay_type' => 'nullable|in:bulanan,harian,jam', 'base_pay' => $money, 'allowance' => $money]],
            'outlets' => [M\Outlet::class, ['produk.lihat', 'laporan', 'kasir.jual'], ['pengaturan'], ['name' => 'required|string|max:80', 'code' => ['required', 'regex:/^[A-Z0-9]{1,6}$/'], 'type' => 'nullable|in:toko,gudang,dapur', 'address' => 'nullable|string|max:250', 'phone' => 'nullable|string|max:30', 'lat' => 'nullable|numeric|between:-90,90', 'lng' => 'nullable|numeric|between:-180,180',
                'is_franchise' => 'boolean', 'royalty_bp' => $bp, 'active' => 'boolean']],
            'work_schedules' => [M\WorkSchedule::class, ['karyawan.ubah', 'kasir.jual'], ['karyawan.ubah'], ['outlet_id' => 'required|ref:Outlet', 'user_id' => 'required|ref:User', 'date' => 'required|date_format:Y-m-d', 'start' => ['required', 'regex:/^\d\d:\d\d$/'], 'end' => ['required', 'regex:/^\d\d:\d\d$/'], 'note' => 'nullable|string|max:150']],
            'sales_targets' => [M\SalesTarget::class, ['laporan'], ['karyawan.ubah'], ['outlet_id' => 'ref:Outlet', 'user_id' => 'ref:User', 'period' => ['required', 'regex:/^\d{4}-\d{2}$/'], 'amount' => 'required|integer|min:1']],
            'accounts' => [M\Account::class, ['keuangan', 'kasir.kas'], ['keuangan'], ['code' => ['required', 'regex:/^\d{4,6}$/'], 'name' => 'required|string|max:100', 'type' => 'required|in:aset,utang,modal,pendapatan,beban']],
            'webhooks' => [M\Webhook::class, ['pengaturan'], ['pengaturan'], ['url' => 'required|url:https|max:400', 'events' => 'required|array|min:1', 'active' => 'boolean']],
        ];

        return $defs[$name] ?? throw new Fail('Data tidak dikenal.', 404);
    }

    private static function clean(string $name, array $rules, Request $r, ?object $old): array
    {
        $v = [];
        foreach ($rules as $k => $rule) {
            $list = is_array($rule) ? $rule : explode('|', $rule);
            foreach ($list as $i => $x) {
                if (is_string($x) && str_starts_with($x, 'ref:')) {
                    $cls = 'App\\Models\\'.substr($x, 4);
                    $list[$i] = function ($attr, $val, $fail) use ($cls) {
                        if ($val !== null && ! $cls::whereKey($val)->exists()) {
                            $fail('Pilihan tidak ditemukan.');
                        }
                    };
                    in_array('required', $list, true) || array_unshift($list, 'nullable');
                }
            }
            $v[$k] = $old ? array_merge(['sometimes'], $list) : $list;
        }

        return $r->validate($v, [], self::labels());
    }

    private static function labels(): array
    {
        return ['name' => 'nama', 'price' => 'harga', 'cost' => 'modal', 'code' => 'kode', 'email' => 'email', 'options' => 'pilihan', 'value' => 'nilai', 'role_id' => 'peran', 'outlet_id' => 'outlet', 'user_id' => 'karyawan', 'date' => 'tanggal', 'amount' => 'jumlah', 'starts_at' => 'waktu', 'permissions' => 'hak'];
    }

    public function index(Request $r, string $name)
    {
        [$cls, $read] = self::def($name);
        Perm::need(...$read);
        $q = $cls::query();
        if ($name === 'customers' && $r->filled('q')) {
            $s = '%'.addcslashes($r->input('q'), '%_\\').'%';
            $q->where(fn ($w) => $w->where('name', 'like', $s)->orWhere('phone', 'like', $s)->orWhere('member_no', 'like', $s));
        }
        foreach (['outlet_id', 'user_id', 'customer_id', 'period', 'status', 'kind'] as $k) {
            if ($r->filled($k) && isset(self::def($name)[3][$k])) {
                $q->where($k, $r->input($k));
            }
        }
        if ($r->filled('from') && $name === 'work_schedules') {
            $q->whereBetween('date', [$r->input('from'), $r->input('to')]);
        }
        $rows = $q->latest()->limit(20000)->get();
        if ($name === 'products' && ! Ctx::$user->can_do('produk.modal')) {
            $rows->makeHidden(['cost', 'commission_bp', 'commission_amount']);
        }
        if ($name === 'users') {
            $rows->each(fn ($u) => $u->setAttribute('has_pin', (bool) $u->pin_key)->setAttribute('has_password', (bool) $u->password));
            Ctx::$user->can_do('karyawan.gaji') || $rows->makeHidden(['base_pay', 'allowance', 'commission_bp', 'pay_type']);
        }

        return $rows;
    }

    public function store(Request $r, string $name)
    {
        return $this->save($r, $name, null);
    }

    public function update(Request $r, string $name, string $id)
    {
        [$cls] = self::def($name);

        return $this->save($r, $name, $cls::find($id) ?? throw new Fail('Data tidak ditemukan.', 404));
    }

    private function save(Request $r, string $name, $m)
    {
        [$cls, , $write, $rules] = self::def($name);
        Perm::need(...$write);
        $d = self::clean($name, $rules, $r, $m);
        $before = $m?->getAttributes();
        $m ??= new $cls;
        $this->before($name, $m, $d, $r);
        $m->fill($d);
        $m->save();
        $this->after($name, $m, $before, $r);

        return $m->refresh();
    }

    private function before(string $name, $m, array &$d, Request $r): void
    {
        $me = Ctx::$user;
        switch ($name) {
            case 'products':
                if (! $me->can_do('produk.modal')) {
                    unset($d['cost'], $d['commission_bp'], $d['commission_amount']);
                }
                if (($d['ppob_kind'] ?? null) === 'pascabayar') {
                    $d['open_price'] = true; // nilainya mengikuti tagihan pelanggan
                }
                foreach (['sku', 'barcode', 'image', 'ppob_sku'] as $k) {
                    if (array_key_exists($k, $d)) {
                        $d[$k] = trim((string) $d[$k]) ?: null;
                    }
                }
                if (! empty($d['image']) && ! preg_match('#^/gambar/[A-Za-z0-9/_\-.]+$#', $d['image'])) {
                    throw new Fail('Gambar harus diunggah lewat aplikasi.');
                }
                if (! empty($d['sku']) && M\Product::where('sku', $d['sku'])->when($m->exists, fn ($q) => $q->whereKeyNot($m->id))->exists()) {
                    throw new Fail("SKU {$d['sku']} sudah dipakai.");
                }
                foreach ($d['components'] ?? [] as $c) {
                    if (! M\Product::whereKey($c['product_id'] ?? '')->exists() || ($c['product_id'] ?? '') === $m->id) {
                        throw new Fail('Bahan atau isi paket tidak sah.');
                    }
                }
                foreach (['prices' => ['outlet_id', 'level_id', 'min_qty_m', 'price'], 'units' => ['name', 'barcode', 'factor_m', 'price'], 'components' => ['product_id', 'qty_m']] as $k => $keys) {
                    if (isset($d[$k])) {
                        $d[$k] = array_values(array_map(function ($x) use ($keys) {
                            $o = [];
                            foreach ($keys as $kk) {
                                $o[$kk] = in_array($kk, ['price', 'min_qty_m', 'factor_m', 'qty_m'], true) ? max(0, (int) ($x[$kk] ?? 0)) : (($x[$kk] ?? null) ?: null);
                            }

                            return $o;
                        }, $d[$k])) ?: null;
                    }
                }
                break;
            case 'modifier_groups':
                $d['options'] = isset($d['options']) ? array_values(array_map(fn ($o) => ['id' => $o['id'] ?? null ?: (string) Str::uuid7(), 'name' => mb_substr((string) ($o['name'] ?? ''), 0, 80) ?: throw new Fail('Nama pilihan wajib diisi.'), 'price' => max(0, (int) ($o['price'] ?? 0)),
                    'product_id' => ! empty($o['product_id']) && M\Product::whereKey($o['product_id'])->exists() ? $o['product_id'] : null, 'qty_m' => max(0, (int) ($o['qty_m'] ?? 0))], $d['options'])) : $m->options;
                break;
            case 'customers':
                if (array_key_exists('phone', $d)) {
                    $d['phone'] = Phone::norm($d['phone']);
                }
                if (isset($d['credit_limit']) && $d['credit_limit'] !== (int) $m->credit_limit) {
                    Perm::need('pelanggan.piutang');
                }
                break;
            case 'vouchers':
                if (isset($d['code'])) {
                    $d['code'] = strtoupper(preg_replace('/\s+/', '', $d['code']));
                    if (M\Voucher::withTrashed()->where('code', $d['code'])->when($m->exists, fn ($q) => $q->whereKeyNot($m->id))->exists()) {
                        throw new Fail('Kode voucher sudah ada.');
                    }
                }
                break;
            case 'dining_tables':
                $m->exists || $m->qr_token = Str::random(20);
                break;
            case 'bookings':
                $m->exists || $m->token = Str::random(24);
                if (isset($d['phone'])) {
                    $d['phone'] = Phone::norm($d['phone']);
                }
                self::clash($m, $d);
                break;
            case 'roles':
                if ($m->locked) {
                    throw new Fail('Peran Pemilik tidak bisa diubah.');
                }
                if (isset($d['permissions'])) {
                    $d['permissions'] = array_values(array_intersect(array_keys(Perm::ALL), $d['permissions']));
                }
                if (array_diff([...($m->permissions ?? []), ...($d['permissions'] ?? [])], $me->role->permissions)) {
                    throw new Fail('Anda hanya bisa mengatur hak yang Anda punya sendiri.', 403);
                }
                break;
            case 'users':
                // Tidak boleh memberi atau mengubah hak yang lebih tinggi dari haknya sendiri.
                $mine = $me->role->permissions;
                foreach ([$m->role_id, $d['role_id'] ?? null] as $rid) {
                    if ($rid && array_diff(M\Role::withTrashed()->find($rid)?->permissions ?? [], $mine)) {
                        throw new Fail('Hanya pemilik yang bisa mengatur karyawan dengan peran ini.', 403);
                    }
                }
                // Pengatur yang dibatasi ke outlet tertentu tidak bisa menyentuh atau memberi outlet lain. Daftar kosong berarti semua outlet.
                if ($me->outlet_ids) {
                    $new = array_key_exists('outlet_ids', $d) || ! $m->exists ? ($d['outlet_ids'] ?? []) : $m->outlet_ids;
                    foreach ($m->exists ? [$m->outlet_ids, $new] : [$new] as $l) {
                        if (! $l || array_diff($l, $me->outlet_ids)) {
                            throw new Fail('Anda hanya bisa mengatur karyawan di outlet Anda sendiri.', 403);
                        }
                    }
                }
                if ($m->id === $me->id && (isset($d['role_id']) && $d['role_id'] !== $m->role_id || ($d['active'] ?? true) === false)) {
                    throw new Fail('Anda tidak bisa mengubah peran atau menonaktifkan akun sendiri.');
                }
                if (! $me->can_do('karyawan.gaji')) {
                    unset($d['base_pay'], $d['allowance'], $d['commission_bp'], $d['pay_type']);
                }
                if (array_key_exists('email', $d)) {
                    $d['email'] = $d['email'] ? strtolower($d['email']) : null;
                    if ($d['email'] && M\User::withoutGlobalScopes()->where('email', $d['email'])->when($m->exists, fn ($q) => $q->where('id', '!=', $m->id))->exists()) {
                        throw new Fail('Email sudah dipakai akun lain.');
                    }
                }
                if ($pin = $r->input('pin')) {
                    Pin::weak((string) $pin) && throw new Fail('PIN harus 6 angka dan tidak mudah ditebak.');
                    $m->setPin((string) $pin);
                }
                if ($pw = $r->input('password')) {
                    strlen($pw) >= 8 || throw new Fail('Kata sandi minimal 8 huruf.');
                    $d['password'] = $pw;
                }
                break;
            case 'outlets':
                if (isset($d['code']) && M\Outlet::withTrashed()->where('code', $d['code'])->when($m->exists, fn ($q) => $q->whereKeyNot($m->id))->exists()) {
                    throw new Fail('Kode outlet sudah dipakai.');
                }
                break;
            case 'accounts':
                if ($m->system) {
                    throw new Fail('Akun bawaan tidak bisa diubah.');
                }
                if (isset($d['code']) && M\Account::where('code', $d['code'])->when($m->exists, fn ($q) => $q->whereKeyNot($m->id))->exists()) {
                    throw new Fail('Kode akun sudah dipakai.');
                }
                break;
            case 'webhooks':
                \App\Console\Commands\SendWebhooks::guard($d['url'] ?? $m->url);
                $m->exists || $m->secret = Str::random(40);
                $d['events'] = array_values(array_intersect(\App\Services\Hooks::EVENTS, $d['events'] ?? $m->events ?? []));
                break;
        }
    }

    /** Meja atau petugas yang sama tidak boleh dipesan di waktu yang bertabrakan. */
    public static function clash($m, array $d): void
    {
        $g = fn ($k) => array_key_exists($k, $d) ? $d[$k] : $m->$k;
        if (in_array($g('status'), ['batal', 'tidak_datang', 'selesai'], true)) {
            return;
        }
        $a = \Carbon\CarbonImmutable::parse($g('starts_at'))->utc();
        $mins = $g('product_id') ? (int) M\Product::whereKey($g('product_id'))->value('duration_min') : 0;
        $b = $g('ends_at') ? \Carbon\CarbonImmutable::parse($g('ends_at'))->utc() : $a->addMinutes($mins ?: 120);
        foreach (['table_id' => 'Meja', 'staff_id' => 'Petugas'] as $k => $n) {
            if ($g($k) && M\Booking::where($k, $g($k))->when($m->exists, fn ($q) => $q->whereKeyNot($m->id))->whereNotIn('status', ['batal', 'tidak_datang', 'selesai'])->where('starts_at', '<', $b)
                ->where(fn ($q) => $q->where('ends_at', '>', $a)->orWhere(fn ($w) => $w->whereNull('ends_at')->where('starts_at', '>', $a->subMinutes(120))))->exists()) {
                throw new Fail("$n sudah dipesan di waktu itu.");
            }
        }
    }

    private function after(string $name, $m, ?array $before, Request $r): void
    {
        if ($name === 'products') {
            if ($before && ((int) $before['price'] !== $m->price)) {
                Audit::log('harga', "Harga {$m->name} diubah dari ".Audit::rp((int) $before['price']).' ke '.Audit::rp($m->price), ['subject_type' => 'product', 'subject_id' => $m->id]);
            }
            if ($before && $before['name'] !== $m->name) {
                M\Product::where('parent_id', $m->id)->get()->each->update(['name' => $m->name]);
            }
        }
        if ($name === 'users') {
            if (! $m->active || $r->input('password')) {
                \DB::table('tokens')->where('user_id', $m->id)->where('id', '!=', $r->attributes->get('token_id'))->delete();
            }
            Audit::log('karyawan', ($before ? 'Mengubah' : 'Menambah')." karyawan {$m->name}", ['subject_type' => 'user', 'subject_id' => $m->id]);
        }
        if ($name === 'roles') {
            Audit::log('peran', "Hak peran {$m->name} disimpan", ['subject_type' => 'role', 'subject_id' => $m->id]);
        }
        if ($name === 'webhooks' && ! $before) {
            $m->makeVisible('secret');
        }
        if ($name === 'accounts') {
            Books::flush();
        }
    }

    public function destroy(string $name, string $id)
    {
        [$cls, , $write] = self::def($name);
        Perm::need(...$write);
        $m = $cls::find($id) ?? throw new Fail('Data tidak ditemukan.', 404);
        $block = match ($name) {
            'products' => M\Product::where('parent_id', $id)->exists() ? 'Hapus variannya dulu.' : (M\Stock::where('product_id', $id)->where('qty_m', '!=', 0)->exists() ? 'Stoknya belum nol. Nonaktifkan saja, atau nolkan lewat opname.' : null),
            'customers' => $m->debt != 0 || $m->store_credit != 0 ? 'Pelanggan ini masih punya piutang atau saldo.' : null,
            'roles' => array_diff($m->permissions ?? [], Ctx::$user->role->permissions) ? 'Anda hanya bisa mengatur hak yang Anda punya sendiri.' : ($m->locked ? 'Peran Pemilik tidak bisa dihapus.' : (M\User::where('role_id', $id)->exists() ? 'Masih ada karyawan dengan peran ini.' : null)),
            'users' => $id === Ctx::$user->id ? 'Anda tidak bisa menghapus akun sendiri.' : (array_diff($m->role?->permissions ?? [], Ctx::$user->role->permissions) || (Ctx::$user->outlet_ids && (! $m->outlet_ids || array_diff($m->outlet_ids, Ctx::$user->outlet_ids))) ? 'Hanya pemilik yang bisa menghapus karyawan ini.' : null),
            'outlets' => M\Outlet::count() <= 1 ? 'Harus ada minimal satu outlet.' : (M\Order::where('outlet_id', $id)->exists() || M\Stock::where('outlet_id', $id)->where('qty_m', '!=', 0)->exists() ? 'Outlet ini sudah punya transaksi atau stok. Nonaktifkan saja.' : null),
            'dining_tables' => M\Order::where('table_id', $id)->where('status', 'buka')->exists() ? 'Meja ini masih terisi.' : null,
            'accounts' => $m->system || M\JournalLine::where('account_id', $id)->exists() ? 'Akun ini sudah dipakai atau bawaan.' : null,
            default => null,
        };
        if ($block) {
            throw new Fail($block);
        }
        if ($name === 'products') {
            $m->update(['sku' => null, 'barcode' => null]);
        }
        if ($name === 'users') {
            $m->update(['email' => null, 'active' => false]);
            \DB::table('tokens')->where('user_id', $id)->delete();
        }
        if ($name === 'outlets' || $name === 'vouchers') {
            $m->update(['code' => ($name === 'outlets' ? '' : 'X').strtoupper(Str::random(6))]);
        }
        $m->delete();
        Audit::log('hapus', "Menghapus $name: ".($m->name ?? $m->code ?? $id), ['subject_type' => $name === 'products' ? 'product' : $name, 'subject_id' => $id]);

        return ['ok' => true];
    }
}
