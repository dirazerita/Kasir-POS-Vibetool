<?php

namespace App\Services;

use App\Http\Controllers\AuthController;
use App\Models as M;
use App\Support\Ctx;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/** Usaha contoh. Semua nama, orang, dan angka di sini karangan. */
class DemoData
{
    public const PIN = '482915';

    private const MENU = [
        'resto' => [
            'Kopi' => ['#8a5a3b', [['Kopi susu aren', 22000, 7000, 'kopi'], ['Americano', 18000, 4500, 'kopi'], ['Cappuccino', 25000, 8000, 'kopi'], ['Kopi tubruk', 12000, 3000, null]]],
            'Non-kopi' => ['#4d8b57', [['Teh tarik', 15000, 4500, 'minum'], ['Cokelat dingin', 23000, 8000, 'minum'], ['Es jeruk', 12000, 4000, null], ['Air mineral', 6000, 3000, null]]],
            'Makanan' => ['#c2573a', [['Nasi goreng kampung', 28000, 12000, 'pedas'], ['Mi goreng jawa', 26000, 11000, 'pedas'], ['Ayam geprek', 25000, 11500, 'pedas'], ['Nasi putih', 6000, 2000, null]]],
            'Camilan' => ['#c08a1e', [['Pisang goreng keju', 18000, 7000, null], ['Kentang goreng', 20000, 8000, null], ['Roti bakar cokelat', 17000, 6000, null]]],
        ],
        'toko' => [
            'Sembako' => ['#c08a1e', [['Beras 5 kg', 74000, 66000, null], ['Minyak goreng 1 L', 19500, 17000, null], ['Gula pasir 1 kg', 18000, 16000, null], ['Telur ayam', 29000, 25500, 'kilo']]],
            'Minuman' => ['#2f7fa8', [['Air mineral 600 ml', 4000, 2600, null], ['Teh botol', 5000, 3600, null], ['Kopi saset isi 10', 16000, 13500, null]]],
            'Makanan ringan' => ['#c2573a', [['Keripik singkong', 9000, 6500, null], ['Biskuit kelapa', 11000, 8300, null], ['Mi instan', 3500, 2900, null]]],
            'Rumah tangga' => ['#4d8b57', [['Sabun cuci piring', 14000, 11000, null], ['Deterjen 800 g', 21000, 17500, null], ['Tisu gulung', 12000, 9000, null]]],
        ],
        'jasa' => [
            'Laundry' => ['#2f7fa8', [['Cuci setrika', 8000, 0, 'jasakilo'], ['Cuci kilat 6 jam', 14000, 0, 'jasakilo'], ['Bed cover', 35000, 0, 'jasa'], ['Sepatu', 30000, 0, 'jasa']]],
            'Potong rambut' => ['#8a5a3b', [['Potong rambut dewasa', 45000, 0, 'jasa'], ['Potong rambut anak', 35000, 0, 'jasa'], ['Cukur jenggot', 20000, 0, 'jasa']]],
            'Produk' => ['#4d8b57', [['Pomade 80 g', 65000, 42000, null], ['Sampo 200 ml', 38000, 25000, null], ['Pewangi pakaian', 22000, 14000, null]]],
        ],
    ];

    public static function make(string $type): M\User
    {
        $names = ['resto' => 'Kedai Contoh', 'toko' => 'Toko Contoh', 'jasa' => 'Jasa Contoh'];
        $set = ['payment_provider' => 'demo', 'edc_provider' => 'demo', 'ppob_provider' => 'demo', 'courier_provider' => 'demo', 'wa_provider' => 'demo', 'ai_provider' => 'demo', 'chat_hours' => 'Setiap hari 08.00 sampai 21.00', 'store_open' => true, 'table_order_open' => true, 'booking_open' => true, 'store_delivery_fee' => 10000, 'receipt_footer' => 'Terima kasih, sampai jumpa lagi'];
        $set += match ($type) {
            'resto' => ['tax_type' => 'pbjt', 'tax_name' => 'Pajak resto', 'tax_bp' => 1000, 'service_bp' => 500],
            'toko' => ['tax_type' => 'ppn', 'tax_name' => 'PPN', 'tax_bp' => 1100, 'tax_inclusive' => true],
            default => [],
        };
        $owner = AuthController::build(['business' => $names[$type], 'type' => $type, 'name' => 'Sari (pemilik)', 'pin' => self::PIN, 'settings' => $set, 'outlet' => 'Pusat'], true);
        Ctx::$user = $owner;
        $roles = M\Role::pluck('id', 'name');
        $staff = [];
        foreach ([['Dimas', 'Kasir', 100], ['Ayu', 'Kasir', 100], ['Bagus', 'Manajer', 0], ['Rini', $type === 'resto' ? 'Dapur' : 'Gudang', 0]] as [$n, $role, $com]) {
            $u = new M\User(['name' => $n, 'role_id' => $roles[$role], 'commission_bp' => $com, 'pay_type' => 'bulanan', 'base_pay' => 2800000, 'allowance' => 200000]);
            $u->setPin(self::PIN);
            $u->save();
            $staff[] = $u->load('role');
        }
        $o = M\Outlet::first();
        $o->update(['address' => 'Jalan Contoh No. 1', 'lat' => null]);
        $o2 = M\Outlet::create(['name' => 'Cabang Timur', 'code' => 'B', 'address' => 'Jalan Contoh No. 2', 'is_franchise' => true, 'royalty_bp' => 500]);

        // ---------- produk
        $kitchen = $type === 'resto' ? M\Station::create(['name' => 'Dapur', 'late_minutes' => 15]) : null;
        $bar = $type === 'resto' ? M\Station::create(['name' => 'Bar', 'late_minutes' => 8]) : null;
        $mods = [];
        if ($type === 'resto') {
            $g = fn ($n, $min, $max, $opts) => M\ModifierGroup::create(['name' => $n, 'min_select' => $min, 'max_select' => $max, 'options' => array_map(fn ($x) => ['id' => (string) Str::uuid7(), 'name' => $x[0], 'price' => $x[1], 'product_id' => null, 'qty_m' => 0], $opts)])->id;
            $sugar = $g('Gula', 1, 1, [['Normal', 0], ['Sedikit', 0], ['Tanpa gula', 0]]);
            $mods = ['kopi' => [$sugar, $g('Tambahan kopi', 0, 3, [['Ekstra espresso', 6000], ['Susu gandum', 8000], ['Krim', 5000]])], 'minum' => [$sugar], 'pedas' => [$g('Tingkat pedas', 1, 1, [['Tidak pedas', 0], ['Sedang', 0], ['Pedas', 0]]), $g('Tambahan lauk', 0, 2, [['Telur ceplok', 5000], ['Kerupuk', 3000]])]];
        }
        $prods = [];
        $n = 0;
        foreach (self::MENU[$type] as $cat => [$color, $items]) {
            $c = M\Category::create(['name' => $cat, 'color' => $color, 'sort' => $n, 'station_id' => $type === 'resto' ? (in_array($cat, ['Makanan', 'Camilan'], true) ? $kitchen->id : $bar->id) : null]);
            foreach ($items as [$name, $price, $cost, $tag]) {
                $n++;
                $jasa = str_starts_with((string) $tag, 'jasa');
                $prods[] = M\Product::create(['category_id' => $c->id, 'name' => $name, 'sku' => sprintf('%s%03d', strtoupper(substr($type, 0, 1)), $n), 'barcode' => $type === 'toko' ? self::ean(899000000000 + $n) : null,
                    'type' => $jasa ? 'jasa' : 'barang', 'price' => $price, 'cost' => $cost, 'unit' => in_array($tag, ['kilo', 'jasakilo'], true) ? 'kg' : 'pcs', 'by_weight' => in_array($tag, ['kilo', 'jasakilo'], true),
                    'track_stock' => ! $jasa && ! ($type === 'resto' && in_array($cat, ['Kopi', 'Makanan'], true)), 'min_stock_m' => $jasa ? 0 : 8000, 'modifier_group_ids' => $mods[$tag] ?? null, 'favorite' => $n % 4 === 1,
                    'duration_min' => $jasa ? 45 : 0, 'units' => $name === 'Mi instan' ? [['name' => 'dus', 'barcode' => self::ean(899000009999), 'factor_m' => 40000, 'price' => 128000]] : null,
                    'prices' => $name === 'Mi instan' ? [['outlet_id' => null, 'level_id' => null, 'min_qty_m' => 10000, 'price' => 3300]] : null]);
            }
        }
        if ($type === 'resto') {
            $raw = [];
            foreach ([['Biji kopi', 'g', 180, 5000], ['Susu segar', 'ml', 22, 20000], ['Gula aren', 'g', 40, 6000], ['Beras', 'g', 14, 30000], ['Ayam fillet', 'g', 55, 9000]] as [$nm, $u, $cst, $q]) {
                $raw[$nm] = M\Product::create(['name' => $nm, 'type' => 'bahan', 'unit' => $u, 'price' => 0, 'cost' => $cst, 'online' => false, 'min_stock_m' => $q * 200]);
                $raw[$nm]->setAttribute('awal', $q);
            }
            $set = fn ($i, $r) => $prods[$i]->update(['components' => array_map(fn ($k) => ['product_id' => $raw[$k]->id, 'qty_m' => $r[$k] * 1000], array_keys($r))]);
            $set(0, ['Biji kopi' => 18, 'Susu segar' => 120, 'Gula aren' => 20]);
            $set(1, ['Biji kopi' => 18]);
            $set(2, ['Biji kopi' => 18, 'Susu segar' => 150]);
            $set(3, ['Biji kopi' => 14]);
            $set(8, ['Beras' => 120]);
            $set(10, ['Beras' => 120, 'Ayam fillet' => 100]);
            $set(11, ['Beras' => 100]);
        }
        if ($type === 'toko') {
            $kaos = M\Product::create(['name' => 'Kaos polos', 'category_id' => $prods[0]->category_id, 'price' => 45000, 'cost' => 28000, 'has_variants' => true, 'track_stock' => false]);
            foreach (['Hitam M', 'Hitam L', 'Putih M', 'Putih L'] as $i => $v) {
                $prods[] = M\Product::create(['parent_id' => $kaos->id, 'name' => 'Kaos polos', 'variant_name' => $v, 'category_id' => $kaos->category_id, 'sku' => 'KAOS'.$i, 'price' => 45000, 'cost' => 28000, 'min_stock_m' => 3000]);
            }
            $prods[4]->update(['track_batch' => true]);
            // Tidak ikut dijual di riwayat contoh, hanya untuk mencoba alurnya.
            $c = M\Category::create(['name' => 'Pulsa dan tagihan', 'color' => '#7c5cff', 'sort' => 90]);
            foreach ([['Pulsa contoh 10.000', 'prabayar', 12000, 10400, 'demo10'], ['Token listrik contoh 20.000', 'prabayar', 22000, 20100, 'plndemo20'], ['Tagihan listrik contoh', 'pascabayar', 2500, 0, 'plnpascademo']] as [$nm, $kd, $pr, $cs, $sku]) {
                M\Product::create(['category_id' => $c->id, 'name' => $nm, 'type' => 'ppob', 'price' => $pr, 'cost' => $cs, 'track_stock' => false, 'online' => false, 'open_price' => $kd === 'pascabayar', 'ppob_kind' => $kd, 'ppob_sku' => $sku]);
            }
        }

        // ---------- pemasok dan stok awal lewat pembelian
        $sup = M\Supplier::create(['name' => 'Grosir Contoh', 'phone' => '6281200000001', 'term_days' => 14]);
        $buy = [];
        foreach (M\Product::where('track_stock', true)->where('has_variants', false)->get() as $p) {
            $q = $p->type === 'bahan' ? collect($raw ?? [])->first(fn ($x) => $x->id === $p->id)->awal * 1000 : ($p->by_weight ? 40000 : random_int(25, 90) * 1000);
            $buy[] = ['product_id' => $p->id, 'qty_m' => $q, 'cost' => $p->cost, 'batch_no' => $p->track_batch ? 'B2612' : null, 'expires_on' => $p->track_batch ? now()->addDays(12)->toDateString() : null];
        }
        $po = InventoryDocs::receive(InventoryDocs::savePurchase(['outlet_id' => $o->id, 'supplier_id' => $sup->id, 'items' => $buy, 'supplier_ref' => 'NOTA-1']));
        InventoryDocs::payPurchase($po, intdiv($po->total, 2), 'transfer', Settings::today());

        if ($type !== 'resto') {
            $send = array_map(fn ($l) => ['product_id' => $l['product_id'], 'qty_m' => intdiv($l['qty_m'], 3000) * 1000], $buy);
            InventoryDocs::process(InventoryDocs::process(InventoryDocs::saveDoc(['type' => 'transfer', 'outlet_id' => $o->id, 'to_outlet_id' => $o2->id, 'items' => $send])));
        }

        // ---------- pelanggan, promo, meja
        $tier = M\CustomerTier::create(['name' => 'Silver', 'min_spend' => 0]);
        M\CustomerTier::create(['name' => 'Gold', 'min_spend' => 1000000, 'point_multiplier_bp' => 15000]);
        $ojol = M\PriceLevel::create(['name' => 'Harga ojol', 'channel' => 'gofood', 'channel_fee_bp' => 2000]);
        $prods[0]->update(['prices' => array_merge($prods[0]->prices ?? [], [['outlet_id' => null, 'level_id' => $ojol->id, 'min_qty_m' => 0, 'price' => (int) (ceil($prods[0]->price * 1.2 / 500) * 500)]])]);
        $cust = [];
        foreach ([['Budi Santoso', 1], ['Citra Lestari', 2], ['Eko Prasetyo', 3], ['Fitri Handayani', 4], ['Gilang Ramadhan', 5]] as [$nm, $i]) {
            $cust[] = M\Customer::create(['name' => $nm, 'phone' => '62812000001'.str_pad($i, 2, '0', STR_PAD_LEFT), 'tier_id' => $tier->id, 'credit_limit' => $i === 1 ? 500000 : 0, 'consent_marketing' => $i % 2 === 1, 'birthday' => '199'.$i.'-'.now()->format('m').'-1'.$i]);
        }
        M\Promo::create(['name' => 'Jam tenang diskon 15%', 'type' => 'persen', 'value' => 1500, 'category_ids' => [$prods[0]->category_id], 'time_from' => '14:00', 'time_to' => '16:00', 'max_discount' => 20000]);
        M\Voucher::create(['code' => 'HEMAT10', 'name' => 'Potongan 10%', 'type' => 'persen', 'value' => 1000, 'max_discount' => 25000, 'min_total' => 50000, 'quota' => 100]);
        if ($type === 'resto') {
            foreach ([['Dalam', 'D1', 2, 40, 40], ['Dalam', 'D2', 2, 200, 40], ['Dalam', 'D3', 4, 360, 40], ['Dalam', 'D4', 4, 40, 200], ['Dalam', 'D5', 6, 200, 200], ['Teras', 'T1', 4, 40, 40], ['Teras', 'T2', 4, 200, 40]] as [$a, $nm, $s, $x, $y]) {
                M\DiningTable::create(['outlet_id' => $o->id, 'area' => $a, 'name' => $nm, 'seats' => $s, 'x' => $x, 'y' => $y, 'shape' => $s === 2 ? 'bulat' : 'kotak', 'qr_token' => Str::random(20)]);
            }
        }
        M\SalesTarget::create(['period' => substr(Settings::today(), 0, 7), 'amount' => 15000000]);
        M\Booking::create(['outlet_id' => $o->id, 'kind' => $type === 'jasa' ? 'janji' : 'meja', 'name' => 'Citra Lestari', 'phone' => $cust[1]->phone, 'customer_id' => $cust[1]->id, 'pax' => 4, 'starts_at' => now()->addHours(5), 'ends_at' => now()->addHours(7), 'status' => 'dikonfirmasi', 'token' => Str::random(24),
            'product_id' => $type === 'jasa' ? $prods[4]->id : null, 'staff_id' => $type === 'jasa' ? $staff[0]->id : null]);

        Books::post('modal|awal', now()->subDays(28)->toDateString(), 'Setoran modal awal', ['1102' => 10000000, '3101' => -10000000], null, 'manual');
        self::history($o, $o2, $prods, $staff, $cust, $type);
        foreach ([['5202', 1500000, 'Sewa tempat', 10], ['5206', 420000, 'Listrik dan internet', 6], ['5207', 185000, 'Kantong dan kertas struk', 3]] as [$acc, $amt, $note, $ago]) {
            $e = M\Expense::create(['outlet_id' => $o->id, 'account_id' => Books::id($acc), 'date' => now()->subDays($ago)->toDateString(), 'amount' => $amt, 'method' => 'transfer', 'note' => $note]);
            Books::post("beban|{$e->id}", $e->date->toDateString(), $note, [$acc => $amt, '1102' => -$amt], $o->id, 'expense', $e->id);
        }
        Ctx::$user = null;

        return $owner;
    }

    /** Penjualan 21 hari ke belakang lewat jalur yang sama dengan kasir sungguhan. */
    private static function history(M\Outlet $o, M\Outlet $o2, array $prods, array $staff, array $cust, string $type): void
    {
        mt_srand(7);
        $tz = 'Asia/Jakarta';
        $s = Settings::for($o);
        $k = 0;
        for ($d = 21; $d >= 0; $d--) {
            $day = CarbonImmutable::now($tz)->subDays($d)->startOfDay();
            $cnt = $day->isWeekend() ? 7 : 4;
            for ($i = 0; $i < $cnt; $i++) {
                $at = $day->addHours([8, 10, 12, 12, 13, 17, 19][$i % 7])->addMinutes(mt_rand(0, 59));
                if ($at->isFuture()) {
                    continue;
                }
                $k++;
                $ch = $type === 'resto' ? ['dinein', 'dinein', 'takeaway', 'gofood'][mt_rand(0, 3)] : 'toko';
                $lines = [];
                foreach ((array) array_rand($prods, mt_rand(1, 3)) as $j => $pi) {
                    $p = $prods[$pi];
                    $lines[] = ['id' => (string) Str::uuid7(), 'product_id' => $p->id, 'name' => $p->name.($p->variant_name ? " - {$p->variant_name}" : ''), 'qty_m' => $p->by_weight ? mt_rand(8, 35) * 100 : mt_rand(1, 2) * 1000, 'price' => $p->price, 'line_rev' => 1, 'sort' => $j,
                        'sent_at' => $type === 'resto' ? $at->subMinutes(20)->utc()->toIso8601ZuluString() : null];
                }
                $cu = mt_rand(0, 2) === 0 ? $cust[mt_rand(0, 4)] : null;
                $cfg = PublicService::cfg($s, $ch);
                $method = $ch === 'gofood' ? 'kanal' : ['tunai', 'tunai', 'qris', 'qris', 'kartu'][mt_rand(0, 4)];
                $c = Cart::calc(['lines' => $lines, 'cfg' => $cfg, 'cash_rounding' => $method === 'tunai']);
                $out = $k % 6 === 0 && $type !== 'resto' ? $o2 : $o;
                $ord = SaleService::complete(['id' => (string) Str::uuid7(), 'no' => sprintf('D1-%s-%03d', $at->format('ymd'), $i + 1), 'outlet_id' => $out->id, 'channel' => $ch, 'customer_id' => $cu?->id, 'cfg' => $cfg, 'lines' => $lines, 'pax' => mt_rand(1, 4),
                    'opened_at' => $at->subMinutes(35)->utc()->toIso8601ZuluString(), 'sold_at' => $at->utc()->toIso8601ZuluString(), 'totals' => ['total' => $c['total'], 'rounding' => $c['rounding']],
                    'payments' => [['id' => (string) Str::uuid7(), 'method' => $method, 'amount' => $c['total']]]], $staff[$k % 2]);
                M\OrderItem::where('order_id', $ord->id)->whereNotNull('sent_at')->update(['kitchen' => 'saji', 'ready_at' => $at->subMinutes(mt_rand(4, 14))->utc()]);
            }
        }
    }

    /** Angka pemeriksa barcode EAN-13. */
    public static function ean(int $n): string
    {
        $s = str_pad((string) $n, 12, '0', STR_PAD_LEFT);
        $t = 0;
        for ($i = 0; $i < 12; $i++) {
            $t += (int) $s[$i] * ($i % 2 ? 3 : 1);
        }

        return $s.((10 - $t % 10) % 10);
    }
}
