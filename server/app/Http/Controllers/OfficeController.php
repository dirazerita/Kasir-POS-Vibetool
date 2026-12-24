<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Customer;
use App\Models\Device;
use App\Models\GiftCard;
use App\Models\LedgerEntry;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Serial;
use App\Models\StockDoc;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\Books;
use App\Services\InventoryDocs;
use App\Services\Ledger;
use App\Support\Audit;
use App\Support\Ctx;
use App\Support\Fail;
use App\Support\Perm;
use App\Support\Settings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Produk massal, stok, pembelian, pelanggan, pengaturan, perangkat, cadangan. */
class OfficeController
{
    // ------------------------------------------------------------------ gambar

    public function upload(Request $r)
    {
        Perm::need('produk.ubah', 'pengaturan');
        $f = $r->validate(['file' => 'required|file|max:6144|mimetypes:image/jpeg,image/png,image/webp'])['file'];
        // Digambar ulang supaya ukurannya kecil dan isi berkas yang bukan gambar terbuang.
        [$w, $h] = getimagesize($f->getRealPath()) ?: throw new Fail('Berkas bukan gambar.');
        $w * $h <= 40_000_000 || throw new Fail('Gambar terlalu besar.');
        $src = @imagecreatefromstring((string) file_get_contents($f->getRealPath())) ?: throw new Fail('Gambar tidak bisa dibaca.');
        $k = min(1, 640 / max($w, $h));
        $dst = imagecreatetruecolor(max(1, (int) ($w * $k)), max(1, (int) ($h * $k)));
        imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
        imagecopyresampled($dst, $src, 0, 0, 0, 0, imagesx($dst), imagesy($dst), $w, $h);
        ob_start();
        imagejpeg($dst, null, 82);
        $path = Ctx::id().'/'.Str::random(24).'.jpg';
        Storage::disk('local')->put("gambar/$path", ob_get_clean());

        return ['url' => "/gambar/$path"];
    }

    // ------------------------------------------------------------------ produk

    /** Impor dari Excel. Cocok lewat SKU, lalu barcode, lalu nama. Stok awal dicatat sebagai opname. */
    public function import(Request $r)
    {
        Perm::need('produk.ubah');
        $d = $r->validate(['rows' => 'required|array|min:1|max:5000', 'outlet_id' => 'nullable|uuid']);
        $cats = Category::pluck('id', 'name')->all();
        $new = $upd = 0;
        $err = [];
        $stock = [];
        foreach ($d['rows'] as $i => $x) {
            $name = trim((string) ($x['name'] ?? ''));
            if ($name === '') {
                $err[] = 'Baris '.($i + 2).': nama kosong';

                continue;
            }
            $num = fn ($k) => is_numeric($x[$k] ?? null) ? max(0, (int) round((float) $x[$k])) : null;
            $sku = trim((string) ($x['sku'] ?? '')) ?: null;
            $bar = trim((string) ($x['barcode'] ?? '')) ?: null;
            $p = ($sku ? Product::where('sku', $sku)->first() : null) ?? ($bar ? Product::where('barcode', $bar)->first() : null) ?? Product::where('name', $name)->whereNull('parent_id')->first();
            $cat = trim((string) ($x['category'] ?? ''));
            if ($cat !== '' && ! isset($cats[$cat])) {
                $cats[$cat] = Category::create(['name' => mb_substr($cat, 0, 80)])->id;
            }
            $f = array_filter(['name' => mb_substr($name, 0, 150), 'sku' => $sku, 'barcode' => $bar, 'price' => $num('price'), 'cost' => Ctx::$user->can_do('produk.modal') ? $num('cost') : null, 'unit' => trim((string) ($x['unit'] ?? '')) ?: null,
                'category_id' => $cats[$cat] ?? null, 'min_stock_m' => is_numeric($x['min_stock'] ?? null) ? (int) round($x['min_stock'] * 1000) : null], fn ($v) => $v !== null);
            if ($p) {
                $p->update($f);
                $upd++;
            } else {
                $p = Product::create($f + ['type' => 'barang']);
                $new++;
            }
            if (is_numeric($x['stock'] ?? null)) {
                $stock[$p->id] = ['product_id' => $p->id, 'qty_m' => max(0, (int) round($x['stock'] * 1000)), 'cost' => $p->cost];
            }
        }
        if ($stock && ! empty($d['outlet_id'])) {
            Perm::need('stok.ubah');
            InventoryDocs::process(InventoryDocs::saveDoc(['type' => 'opname', 'outlet_id' => $d['outlet_id'], 'items' => array_values($stock), 'meta' => ['awal' => true], 'note' => 'Stok awal dari impor']));
        }
        Audit::log('impor', "Impor produk: $new baru, $upd diperbarui");

        return ['new' => $new, 'updated' => $upd, 'errors' => array_slice($err, 0, 50)];
    }

    /** Ubah harga banyak barang sekaligus. */
    public function reprice(Request $r)
    {
        Perm::need('produk.ubah');
        $d = $r->validate(['product_ids' => 'required|array|min:1', 'mode' => 'required|in:persen,nominal,margin', 'value' => 'required|integer|between:-1000000000,1000000000', 'round_to' => 'nullable|integer|min:1|max:10000']);
        $n = 0;
        foreach (Product::whereIn('id', $d['product_ids'])->get() as $p) {
            $v = match ($d['mode']) {
                'persen' => (int) round($p->price * (10000 + $d['value']) / 10000),
                'nominal' => $p->price + $d['value'],
                'margin' => (int) round($p->cost * (10000 + $d['value']) / 10000),
            };
            $st = $d['round_to'] ?? 100;
            $v = max(0, (int) (ceil($v / $st) * $st));
            if ($v !== $p->price) {
                $p->update(['price' => $v]);
                $n++;
            }
        }
        Audit::log('harga', "Ubah harga massal {$n} produk ({$d['mode']} {$d['value']})");

        return ['updated' => $n];
    }

    // ------------------------------------------------------------------ stok

    public function purchases(Request $r)
    {
        Perm::need('stok.beli');

        return Purchase::whereIn('outlet_id', Ctx::$user->outlets())->when($r->filled('status'), fn ($q) => $q->where('status', $r->query('status')))->latest()->limit(300)->get();
    }

    public function savePurchase(Request $r, ?string $id = null)
    {
        Perm::need('stok.beli');

        return InventoryDocs::savePurchase($r->all(), $id ? Purchase::findOrFail($id) : null);
    }

    public function purchaseAction(Request $r, string $id, string $act)
    {
        Perm::need('stok.beli');
        $p = Purchase::findOrFail($id);
        Perm::outlet($p->outlet_id);

        return match ($act) {
            'terima' => InventoryDocs::receive($p, $r->input('lines')),
            'bayar' => InventoryDocs::payPurchase($p, (int) $r->input('amount'), (string) $r->input('method', 'transfer'), $r->input('date') ?: Settings::today()),
            'pesan' => tap($p, fn ($p) => $p->status === 'draf' ? $p->update(['status' => 'dipesan']) : throw new Fail('Hanya draf yang bisa dipesan.')),
            'batal' => tap($p, fn ($p) => in_array($p->status, ['draf', 'dipesan'], true) ? $p->update(['status' => 'batal']) : throw new Fail('Pembelian yang sudah diterima tidak bisa dibatalkan. Pakai retur pembelian.')),
            default => throw new Fail('Tindakan tidak dikenal.'),
        };
    }

    public function docs(Request $r)
    {
        Perm::need('stok.lihat', 'stok.ubah');
        $o = Ctx::$user->outlets();

        return StockDoc::where(fn ($q) => $q->whereIn('outlet_id', $o)->orWhereIn('to_outlet_id', $o))->when($r->filled('type'), fn ($q) => $q->where('type', $r->query('type')))->latest()->limit(300)->get();
    }

    public function saveDoc(Request $r, ?string $id = null)
    {
        Perm::need('stok.ubah');
        $d = InventoryDocs::saveDoc($r->all(), $id ? StockDoc::findOrFail($id) : null);

        return $r->boolean('process') ? InventoryDocs::process($d) : $d;
    }

    public function processDoc(Request $r, string $id)
    {
        Perm::need('stok.ubah');
        $d = StockDoc::findOrFail($id);
        if ($r->filled('received') && $d->status === 'dikirim') {
            $d->items = array_map(fn ($l) => isset($r->input('received')[$l['id']]) ? ['received_m' => max(0, (int) $r->input('received')[$l['id']]), 'counted' => true] + $l : $l, $d->items);
            $d->save();
        }

        return InventoryDocs::process($d);
    }

    public function cancelDoc(string $id)
    {
        Perm::need('stok.ubah');
        $d = StockDoc::findOrFail($id);
        $d->status === 'draf' || throw new Fail('Hanya draf yang bisa dibatalkan.');
        $d->update(['status' => 'batal']);

        return $d;
    }

    public function movements(Request $r)
    {
        Perm::need('stok.lihat');
        $names = User::withTrashed()->pluck('name', 'id');
        $rows = StockMovement::whereIn('outlet_id', Ctx::$user->outlets())->where('product_id', $r->query('product_id'))->when($r->filled('outlet'), fn ($q) => $q->where('outlet_id', $r->query('outlet')))
            ->orderByDesc('moved_at')->orderByDesc('id')->limit(300)->get()->each(fn ($m) => $m->setAttribute('user', $names[$m->user_id] ?? null));

        return Ctx::$user->can_do('produk.modal') ? $rows : $rows->makeHidden(['unit_cost', 'value']);
    }

    public function serials(Request $r)
    {
        Perm::need('stok.lihat', 'kasir.jual');
        $q = trim((string) $r->query('q'));

        return Serial::when($q !== '', fn ($w) => $w->where('serial', 'like', addcslashes($q, '%_\\').'%'))->when($r->filled('product_id'), fn ($w) => $w->where('product_id', $r->query('product_id')))->limit(200)->get()->map(function ($s) {
            $p = Product::withTrashed()->find($s->product_id);
            $o = $s->order_id ? Order::find($s->order_id) : null;

            return $s->only(['id', 'serial', 'status', 'outlet_id']) + ['product' => $p?->name, 'order_no' => $o?->no, 'sold_at' => $o?->sold_at?->toIso8601ZuluString(), 'warranty_until' => $o?->sold_at && $p?->warranty_days ? $o->sold_at->addDays($p->warranty_days)->toDateString() : null];
        });
    }

    // ------------------------------------------------------------------ pelanggan

    public function customer(string $id)
    {
        Perm::need('pelanggan.lihat');
        $c = Customer::findOrFail($id);

        return ['customer' => $c, 'ledger' => LedgerEntry::where('customer_id', $id)->latest()->orderByDesc('id')->limit(200)->get(), 'packages' => \App\Models\CustomerPackage::where('customer_id', $id)->get(),
            'orders' => Order::with('items')->where('customer_id', $id)->where('status', 'selesai')->latest('sold_at')->limit(50)->get()->makeHidden('cogs')];
    }

    public function adjustCustomer(Request $r, string $id)
    {
        Perm::need('promo.ubah');
        $d = $r->validate(['kind' => 'required|in:poin,saldo', 'amount' => 'required|integer|not_in:0', 'note' => 'required|string|max:200', 'method' => 'nullable|in:tunai,brankas,transfer']);
        $c = Customer::findOrFail($id);
        $u = (string) Str::uuid7();
        Ledger::add($id, $d['kind'], $d['amount'], "ubah|$u", ['note' => $d['note'], 'method' => $d['method'] ?? null]);
        if ($d['kind'] === 'saldo') { // isi saldo: uang masuk; tanpa uang berarti hadiah
            $a = ! empty($d['method']) ? Books::cashAccount($d['method']) : '5209';
            Books::post("saldo|$u", Settings::today(), "Saldo {$c->name}", [$a => $d['amount'], '2104' => -$d['amount']], null, 'saldo', $u);
        }
        Audit::log('pelanggan', "Mengubah {$d['kind']} {$c->name} sebesar {$d['amount']}: {$d['note']}", ['subject_type' => 'customer', 'subject_id' => $id, 'warn' => true]);

        return $c->refresh();
    }

    /** Gabungkan pelanggan ganda: semua riwayat pindah ke yang dipertahankan. */
    public function mergeCustomer(Request $r, string $id)
    {
        Perm::need('pelanggan.ubah');
        Perm::need('laporan');
        $keep = Customer::lockForUpdate()->findOrFail($id);
        $drop = Customer::lockForUpdate()->findOrFail($r->input('other_id'));
        $keep->id !== $drop->id || throw new Fail('Pilih pelanggan yang berbeda.');
        foreach (['orders', 'customer_ledger', 'customer_packages', 'bookings', 'vouchers'] as $t) {
            DB::table($t)->where('business_id', Ctx::id())->where('customer_id', $drop->id)->update(['customer_id' => $keep->id]);
        }
        foreach (['debt', 'points', 'store_credit', 'total_spend', 'visits'] as $k) {
            $keep->$k += $drop->$k;
        }
        foreach (['phone', 'email', 'birthday', 'address'] as $k) {
            $keep->$k ??= $drop->$k;
        }
        $keep->save();
        $drop->update(['debt' => 0, 'points' => 0, 'store_credit' => 0, 'phone' => null]);
        $drop->delete();
        Audit::log('pelanggan', "Menggabungkan {$drop->name} ke {$keep->name}", ['subject_type' => 'customer', 'subject_id' => $id]);

        return $keep;
    }

    /** Hapus data pribadi atas permintaan pelanggan (UU PDP). Angka penjualan tetap ada tanpa nama. */
    public function forgetCustomer(string $id)
    {
        Perm::need('pengaturan');
        $c = Customer::findOrFail($id);
        $c->debt === 0 || throw new Fail('Pelanggan masih punya piutang.');
        DB::table('orders')->where('business_id', Ctx::id())->where('customer_id', $id)->update(['guest_name' => null, 'guest_phone' => null]);
        DB::table('bookings')->where('business_id', Ctx::id())->where('customer_id', $id)->update(['name' => 'Dihapus', 'phone' => null]);
        $c->fill(['name' => 'Pelanggan dihapus', 'phone' => null, 'email' => null, 'birthday' => null, 'address' => null, 'note' => null, 'tags' => null, 'member_no' => null, 'consent_marketing' => false])->save();
        $c->delete();
        Audit::log('pelanggan', 'Data pribadi seorang pelanggan dihapus atas permintaan', ['subject_type' => 'customer', 'subject_id' => $id]);

        return ['ok' => true];
    }

    public function giftCards()
    {
        Perm::need('promo.ubah');

        return GiftCard::latest()->limit(500)->get();
    }

    /** Jual atau terbitkan kartu hadiah. Uangnya menjadi utang toko, bukan penjualan. */
    public function issueGiftCard(Request $r)
    {
        Perm::need('promo.ubah');
        $d = $r->validate(['amount' => 'required|integer|min:1000|max:100000000', 'count' => 'nullable|integer|min:1|max:200', 'method' => 'nullable|in:tunai,brankas,transfer', 'expires_on' => 'nullable|date_format:Y-m-d']);
        $out = [];
        for ($i = 0; $i < ($d['count'] ?? 1); $i++) {
            $g = GiftCard::create(['code' => 'KH'.strtoupper(Str::random(4)).random_int(100000, 999999), 'initial' => $d['amount'], 'balance' => $d['amount'], 'expires_on' => $d['expires_on'] ?? null]);
            Books::post("kartu|{$g->id}", Settings::today(), "Kartu hadiah {$g->code}", [! empty($d['method']) ? Books::cashAccount($d['method']) : '5209' => $d['amount'], '2104' => -$d['amount']], null, 'gift_card', $g->id);
            $out[] = $g;
        }
        Audit::log('kartu_hadiah', 'Menerbitkan '.count($out).' kartu hadiah @'.Audit::rp($d['amount']), ['warn' => empty($d['method'])]);

        return $out;
    }

    /** Daftar kirim pesan: hanya pelanggan yang setuju menerima promo. Pesannya dikirim sendiri lewat wa.me satu per satu. */
    public function audience(Request $r)
    {
        Perm::need('promo.ubah');
        $q = Customer::where('consent_marketing', true)->whereNotNull('phone');
        match ($r->query('segment')) {
            'ultah' => $q->whereRaw("substr(birthday, 6, 2) = ?", [now()->setTimezone(Settings::for()['timezone'])->format('m')]),
            'lama' => $q->where('visits', '>=', 2)->where('last_visit_at', '<', now()->subDays((int) $r->query('days', 45))),
            'setia' => $q->where('visits', '>=', 5),
            default => null,
        };

        return $q->orderByDesc('total_spend')->limit(500)->get(['id', 'name', 'phone', 'birthday', 'visits', 'last_visit_at', 'total_spend', 'points']);
    }

    // ------------------------------------------------------------------ pengaturan

    public function settings(Request $r)
    {
        Perm::need('pengaturan');
        $b = Ctx::business();
        $in = Settings::clean((array) $r->input('settings', []));
        if (($in['payment_provider'] ?? null) === 'demo' && ! $b->is_demo) {
            throw new Fail('Pembayaran demo hanya ada di usaha demo.');
        }
        if (isset($in['payment_provider']) && ! in_array($in['payment_provider'], ['midtrans', 'xendit', 'demo'], true)) {
            throw new Fail('Penyedia pembayaran tidak dikenal.');
        }
        if ($r->filled('outlet_id')) {
            $o = Perm::outlet($r->input('outlet_id'));
            // Yang sama dengan pengaturan usaha tidak perlu disimpan di outlet.
            $base = Settings::for();
            $o->settings = array_filter(array_merge($o->settings ?? [], $in), fn ($v, $k) => $base[$k] !== $v, ARRAY_FILTER_USE_BOTH) ?: null;
            $o->save();
        } else {
            $b->settings = array_merge($b->settings ?? [], $in);
            if ($r->filled('name')) {
                $b->name = mb_substr($r->input('name'), 0, 80);
            }
            if (in_array($r->input('type'), ['toko', 'resto', 'jasa'], true)) {
                $b->type = $r->input('type');
            }
            if ($r->filled('slug')) {
                $sl = Str::slug($r->input('slug'));
                if (strlen($sl) < 3 || \App\Models\Business::where('slug', $sl)->where('id', '!=', $b->id)->exists()) {
                    throw new Fail('Alamat toko sudah dipakai atau terlalu pendek.');
                }
                $b->slug = $sl;
            }
            $b->save();
        }
        Audit::log('pengaturan', 'Mengubah pengaturan: '.implode(', ', array_keys($in)));

        return AuthController::me();
    }

    /** Kunci penyedia pembayaran: bisa diisi dan diganti, tidak pernah ditampilkan lagi. */
    public function secrets(Request $r)
    {
        Perm::need('pengaturan');
        $b = Ctx::business();
        $allow = ['midtrans' => ['server_key', 'signature_key'], 'xendit' => ['secret_key', 'callback_token']];
        if ($r->isMethod('post')) {
            $p = $r->input('provider');
            isset($allow[$p]) || throw new Fail('Penyedia tidak dikenal.');
            $s = $b->secrets ?? [];
            foreach ($allow[$p] as $k) {
                if ($r->filled($k)) {
                    $s[$p][$k] = trim((string) $r->input($k));
                } elseif ($r->has($k) && $r->input($k) === '') {
                    unset($s[$p][$k]);
                }
            }
            $b->secrets = $s;
            $b->save();
            Audit::log('kunci', "Kunci $p diperbarui", ['warn' => true]);
        }
        $out = [];
        foreach ($allow as $p => $ks) {
            foreach ($ks as $k) {
                $v = $b->secrets[$p][$k] ?? '';
                $out[$p][$k] = $v === '' ? null : '••••'.substr($v, -4);
            }
            $out[$p]['webhook'] = url("/api/hook/$p/{$b->id}");
        }

        return $out;
    }

    public function devices()
    {
        Perm::need('pengaturan');
        $q = DB::table('sync_ops')->where('business_id', Ctx::id())->where('status', 'ditolak')->where('created_at', '>=', now()->subDays(30))->selectRaw('device_id, count(*) n')->groupBy('device_id')->pluck('n', 'device_id');

        return Device::orderBy('created_at')->get()->map(fn ($d) => $d->toArray() + ['rejected' => (int) ($q[$d->id] ?? 0)]);
    }

    public function revokeDevice(string $id)
    {
        Perm::need('pengaturan');
        $d = Device::findOrFail($id);
        $d->update(['revoked_at' => now()]);
        DB::table('tokens')->where('device_id', $id)->delete();
        Audit::log('perangkat', "Perangkat {$d->name} dicabut", ['subject_type' => 'device', 'subject_id' => $id, 'warn' => true]);

        return ['ok' => true];
    }

    public function updateDevice(Request $r, string $id)
    {
        Perm::need('pengaturan');
        $d = Device::findOrFail($id);
        $d->update(['name' => mb_substr($r->input('name', $d->name), 0, 60)]);

        return $d;
    }

    public function rejectedOps()
    {
        Perm::need('pengaturan', 'laporan');

        return DB::table('sync_ops')->where('business_id', Ctx::id())->where('status', 'ditolak')->orderByDesc('created_at')->limit(100)->get(['id', 'type', 'error', 'payload', 'created_at', 'device_id']);
    }

    // ------------------------------------------------------------------ kunci API

    public function apiKeys()
    {
        Perm::need('pengaturan');

        return DB::table('tokens')->where('business_id', Ctx::id())->where('kind', 'api')->get(['id', 'name', 'scopes', 'last_used_at', 'created_at']);
    }

    public function createApiKey(Request $r)
    {
        Perm::need('pengaturan');
        $d = $r->validate(['name' => 'required|string|max:60', 'write' => 'boolean']);
        $raw = 'kv_'.Str::random(40);
        DB::table('tokens')->insert(['business_id' => Ctx::id(), 'kind' => 'api', 'hash' => hash('sha256', $raw), 'name' => $d['name'], 'scopes' => json_encode(($d['write'] ?? false) ? ['baca', 'tulis'] : ['baca']), 'created_at' => now(), 'updated_at' => now()]);
        Audit::log('kunci', "Kunci API {$d['name']} dibuat", ['warn' => true]);

        return ['key' => $raw];
    }

    public function deleteApiKey(string $id)
    {
        Perm::need('pengaturan');
        DB::table('tokens')->where('business_id', Ctx::id())->where('kind', 'api')->where('id', $id)->delete();

        return ['ok' => true];
    }

    // ------------------------------------------------------------------ cadangan

    /** Seluruh data usaha dalam satu berkas JSON. Selalu bisa diambil, tanpa syarat paket. */
    public function backup()
    {
        Perm::need('pengaturan');
        Audit::log('cadangan', 'Mengunduh cadangan data', ['warn' => true]);
        $id = Ctx::id();
        $tables = ['outlets', 'roles', 'users', 'categories', 'stations', 'price_levels', 'modifier_groups', 'products', 'stocks', 'stock_movements', 'stock_batches', 'serials', 'suppliers', 'purchases', 'stock_docs', 'customer_tiers', 'customers', 'customer_ledger',
            'customer_packages', 'promos', 'vouchers', 'gift_cards', 'feedbacks', 'dining_tables', 'bookings', 'shifts', 'cash_moves', 'orders', 'order_items', 'payments', 'refunds', 'attendances', 'work_schedules', 'payrolls', 'sales_targets', 'accounts', 'journals', 'expenses', 'bank_lines', 'audit_logs'];
        $name = Ctx::business()->name;

        return response()->streamDownload(function () use ($id, $tables, $name) {
            echo '{"aplikasi":"Kasir Vibetool","usaha":'.json_encode($name).',"dibuat":'.json_encode(now()->toIso8601ZuluString());
            foreach ($tables as $t) {
                echo ','.json_encode($t).':[';
                $first = true;
                foreach (DB::table($t)->where('business_id', $id)->orderBy('id')->lazy(500) as $row) {
                    unset($row->password, $row->pin_key, $row->pin_salt, $row->pin_check);
                    echo ($first ? '' : ',').json_encode($row, JSON_UNESCAPED_UNICODE);
                    $first = false;
                }
                echo ']';
            }
            echo ',"journal_lines":[';
            $first = true;
            foreach (DB::table('journal_lines')->whereIn('journal_id', DB::table('journals')->where('business_id', $id)->select('id'))->orderBy('id')->lazy(500) as $row) {
                echo ($first ? '' : ',').json_encode($row);
                $first = false;
            }
            echo ']}';
        }, 'cadangan-'.Str::slug($name).'-'.now()->format('Ymd').'.json', ['Content-Type' => 'application/json']);
    }
}
