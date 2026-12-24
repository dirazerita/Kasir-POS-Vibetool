<?php

namespace App\Services;

use App\Models\Outlet;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Stock;
use App\Models\StockDoc;
use App\Models\Supplier;
use App\Support\Audit;
use App\Support\Counter;
use App\Support\Ctx;
use App\Support\Fail;
use App\Support\Perm;
use App\Support\Settings;
use Illuminate\Support\Str;

/** Pembelian, transfer, opname, barang rusak, produksi, konsinyasi. */
class InventoryDocs
{
    public const PREFIX = ['opname' => 'OPN', 'transfer' => 'TRF', 'permintaan' => 'MIN', 'rusak' => 'RSK', 'produksi' => 'PRD', 'bongkar' => 'BKR', 'koreksi' => 'KOR', 'retur_beli' => 'RTB'];

    private static function items(array $in, bool $allowZero = false): array
    {
        $out = [];
        $prod = Product::whereIn('id', array_column($in, 'product_id'))->get()->keyBy('id');
        foreach ($in as $l) {
            $p = $prod[$l['product_id'] ?? ''] ?? throw new Fail('Ada barang yang tidak ditemukan.');
            $q = (int) ($l['qty_m'] ?? 0);
            if ($q < 0 || (! $allowZero && $q === 0)) {
                throw new Fail("Isi jumlah untuk {$p->name}.");
            }
            $out[] = ['id' => $l['id'] ?? (string) Str::uuid7(), 'product_id' => $p->id, 'name' => $p->name.($p->variant_name ? " - {$p->variant_name}" : ''), 'qty_m' => $q,
                'unit' => mb_substr((string) ($l['unit'] ?? $p->unit), 0, 20), 'factor_m' => max(1, (int) ($l['factor_m'] ?? 1000)), 'cost' => max(0, (int) ($l['cost'] ?? 0)),
                'received_m' => (int) ($l['received_m'] ?? 0), 'batch_no' => $l['batch_no'] ?? null ?: null, 'expires_on' => $l['expires_on'] ?? null ?: null,
                'serials' => array_values(array_filter((array) ($l['serials'] ?? []))), 'note' => $l['note'] ?? null];
        }
        if (! $out) {
            throw new Fail('Isi minimal satu barang.');
        }

        return $out;
    }

    // ------------------------------------------------------------------ pembelian

    public static function savePurchase(array $d, ?Purchase $p = null): Purchase
    {
        $o = Perm::outlet($d['outlet_id'] ?? $p?->outlet_id);
        if ($p && ! in_array($p->status, ['draf', 'dipesan'], true)) {
            throw new Fail('Pembelian yang sudah diterima tidak bisa diubah.');
        }
        $sup = ! empty($d['supplier_id']) ? Supplier::find($d['supplier_id']) : null;
        $items = self::items($d['items'] ?? []);
        $sub = 0;
        foreach ($items as &$l) {
            $l['received_m'] = 0;
            $sub += Cart::mulDiv($l['cost'], $l['qty_m'], 1000);
        }
        $disc = min($sub, max(0, (int) ($d['discount'] ?? 0)));
        $tax = max(0, (int) ($d['tax'] ?? 0));
        $ship = max(0, (int) ($d['shipping'] ?? 0));
        $date = $d['date'] ?? Settings::today($o);
        $f = ['outlet_id' => $o->id, 'supplier_id' => $sup?->id, 'supplier_ref' => $d['supplier_ref'] ?? null, 'date' => $date,
            'due_date' => $d['due_date'] ?? ($sup && $sup->term_days ? \Carbon\Carbon::parse($date)->addDays($sup->term_days)->toDateString() : null),
            'subtotal' => $sub, 'discount' => $disc, 'tax' => $tax, 'shipping' => $ship, 'total' => $sub - $disc + $tax + $ship, 'items' => $items, 'note' => $d['note'] ?? null,
            'status' => ($d['status'] ?? 'draf') === 'dipesan' ? 'dipesan' : 'draf'];
        if ($p) {
            $p->update($f);

            return $p;
        }

        return Purchase::create($f + ['no' => Counter::doc('BLI'), 'user_id' => Ctx::$user?->id]);
    }

    /**
     * Terima barang, boleh sebagian. Diskon, pajak, dan ongkir dibagi ke harga modal barang menurut nilainya.
     *
     * @param array<string,array{qty_m:int,batch_no?:string,expires_on?:string,serials?:array}>|null $recv per id baris; null = terima semua sisa
     */
    public static function receive(Purchase $p, ?array $recv = null): Purchase
    {
        $p = Purchase::lockForUpdate()->find($p->id);
        if (in_array($p->status, ['diterima', 'batal'], true)) {
            throw new Fail('Pembelian ini sudah '.$p->status.'.');
        }
        Perm::outlet($p->outlet_id);
        $items = $p->items;
        $vals = array_map(fn ($l) => Cart::mulDiv($l['cost'], $l['qty_m'], 1000), $items);
        $landed = Cart::allocate($p->total, $vals);
        $sum = 0;
        $n = Counter::next('terima-'.$p->id);
        foreach ($items as $i => &$l) {
            $r = $recv === null ? ['qty_m' => $l['qty_m'] - $l['received_m']] : ($recv[$l['id']] ?? null);
            $q = (int) ($r['qty_m'] ?? 0);
            if ($q <= 0) {
                continue;
            }
            if ($l['received_m'] + $q > $l['qty_m']) {
                throw new Fail("Jumlah diterima {$l['name']} melebihi pesanan.");
            }
            $prod = Product::find($l['product_id']) ?? throw new Fail("{$l['name']} sudah dihapus.");
            $value = Cart::refundPart($landed[$i], $l['qty_m'], $l['received_m'], $q);
            $base = Cart::mulDiv($q, $l['factor_m'], 1000);
            $unit = $base > 0 ? Cart::mulDiv($value, 1000, $base) : 0;
            $batch = $r['batch_no'] ?? $l['batch_no'] ?? null;
            $moved = StockService::move($p->outlet_id, $prod, $base, 'beli', "beli|{$l['id']}|$n", ['unit_cost' => $unit, 'ref_type' => 'purchase', 'ref_id' => $p->id,
                'batch_no' => $batch, 'expires_on' => $r['expires_on'] ?? $l['expires_on'] ?? null, 'note' => $p->no]);
            $sum += $moved;
            $l['received_m'] += $q;
            if ($prod->track_serial) {
                StockService::addSerials($prod, $p->outlet_id, $r['serials'] ?? $l['serials'] ?? []);
            }
            if ($unit > 0 && $unit !== $prod->cost) {
                $prod->update(['cost' => $unit]);
            }
        }
        unset($l);
        if ($sum === 0) {
            throw new Fail('Tidak ada barang yang diterima.');
        }
        $done = collect($items)->every(fn ($l) => $l['received_m'] >= $l['qty_m']);
        $total = $p->received_value + $sum;
        // Selisih pembulatan harga satuan masuk ke selisih stok, supaya utang selalu tepat sama dengan nota.
        $owe = $done ? $p->total - $p->received_value : $sum;
        Books::post("beli|{$p->id}|$n", Settings::today(Outlet::find($p->outlet_id)), "Terima barang {$p->no}", ['1104' => $sum, '5205' => $owe - $sum, '2101' => -$owe], $p->outlet_id, 'purchase', $p->id);
        $p->update(['items' => $items, 'status' => $done ? 'diterima' : 'sebagian', 'received_value' => $done ? $p->total : $total]);

        return $p;
    }

    public static function payPurchase(Purchase $p, int $amount, string $method, string $date): Purchase
    {
        $p = Purchase::lockForUpdate()->find($p->id);
        if ($amount <= 0 || $amount > $p->received_value - $p->paid) {
            throw new Fail('Pembayaran harus lebih dari nol dan tidak melebihi sisa utang '.Audit::rp($p->received_value - $p->paid).'.');
        }
        if (! in_array($method, ['tunai', 'brankas', 'transfer', 'pemilik'], true)) {
            throw new Fail('Cara bayar tidak dikenal.');
        }
        $n = Counter::next('bayar-'.$p->id);
        Books::post("bayarbeli|{$p->id}|$n", $date, "Bayar {$p->no}", ['2101' => $amount, Books::cashAccount($method) => -$amount], $p->outlet_id, 'bayar_beli', $p->id);
        $p->increment('paid', $amount);

        return $p;
    }

    // ------------------------------------------------------------------ dokumen stok

    public static function saveDoc(array $d, ?StockDoc $doc = null): StockDoc
    {
        $type = $doc?->type ?? $d['type'] ?? '';
        isset(self::PREFIX[$type]) || throw new Fail('Jenis dokumen tidak dikenal.');
        if ($doc && $doc->status !== 'draf') {
            throw new Fail('Dokumen yang sudah diproses tidak bisa diubah.');
        }
        $o = Perm::outlet($d['outlet_id'] ?? $doc?->outlet_id);
        $to = null;
        if (in_array($type, ['transfer', 'permintaan'], true)) {
            $to = Outlet::find($d['to_outlet_id'] ?? '') ?? throw new Fail('Pilih outlet tujuan.');
            $to->id !== $o->id || throw new Fail('Outlet asal dan tujuan sama.');
        }
        $items = self::items($d['items'] ?? [], $type === 'opname');
        $f = ['outlet_id' => $o->id, 'to_outlet_id' => $to?->id, 'date' => $d['date'] ?? Settings::today($o), 'items' => $items, 'meta' => $d['meta'] ?? null, 'note' => $d['note'] ?? null];
        if ($doc) {
            $doc->update($f);

            return $doc;
        }

        return StockDoc::create($f + ['type' => $type, 'no' => Counter::doc(self::PREFIX[$type]), 'status' => 'draf', 'user_id' => Ctx::$user?->id]);
    }

    public static function process(StockDoc $doc): StockDoc
    {
        $doc = StockDoc::lockForUpdate()->find($doc->id);
        Perm::outlet($doc->type === 'transfer' && $doc->status === 'dikirim' ? $doc->to_outlet_id : $doc->outlet_id);
        $ref = ['ref_type' => 'stock_doc', 'ref_id' => $doc->id, 'note' => $doc->no];
        $items = $doc->items;
        $j = [];
        switch ($doc->type.'/'.$doc->status) {
            case 'opname/draf':
                foreach ($items as &$l) {
                    $p = self::prod($l);
                    $have = (int) Stock::where('outlet_id', $doc->outlet_id)->where('product_id', $p->id)->lockForUpdate()->value('qty_m');
                    $l['system_m'] = $have;
                    $diff = $l['qty_m'] - $have;
                    $o = $ref + (isset($l['cost']) && $l['cost'] > 0 && $diff > 0 ? ['unit_cost' => $l['cost']] : []);
                    $v = StockService::move($doc->outlet_id, $p, $diff, 'opname', "opn|{$l['id']}", $o + ['batch_no' => $l['batch_no'] ?? null, 'expires_on' => $l['expires_on'] ?? null]);
                    $l['value'] = $v;
                    $j['1104'] = ($j['1104'] ?? 0) + $v;
                }
                unset($l);
                $j[($doc->meta['awal'] ?? false) ? '3101' : '5205'] = -($j['1104'] ?? 0);
                $status = 'selesai';
                $lost = collect($items)->sum(fn ($l) => min(0, $l['value']));
                if ($lost < 0) {
                    Audit::log('opname', "Opname {$doc->no} menemukan kekurangan ".Audit::rp(-$lost), ['outlet_id' => $doc->outlet_id, 'subject_type' => 'stock_doc', 'subject_id' => $doc->id, 'warn' => true]);
                }
                break;
            case 'transfer/draf':
                foreach ($items as &$l) {
                    $p = self::prod($l);
                    $v = -StockService::move($doc->outlet_id, $p, -self::base($l), 'kirim', "trf|{$l['id']}", $ref);
                    $l['value'] = $v;
                }
                unset($l);
                $status = 'dikirim';
                break;
            case 'transfer/dikirim':
                foreach ($items as &$l) {
                    $p = self::prod($l);
                    $q = self::base($l);
                    $got = isset($l['received_m']) && $l['received_m'] > 0 ? min($q, (int) $l['received_m']) : $q;
                    $unit = Cart::mulDiv($l['value'], 1000, $q);
                    $v = StockService::move($doc->to_outlet_id, $p, $got, 'terima', "trm|{$l['id']}", ['unit_cost' => $unit] + $ref);
                    $j['1104'] = ($j['1104'] ?? 0) + $v - $l['value']; // yang hilang di jalan atau selisih pembulatan
                    $l['received_m'] = $got;
                    if (! empty($l['serials'])) {
                        \App\Models\Serial::where('product_id', $p->id)->whereIn('serial', $l['serials'])->update(['outlet_id' => $doc->to_outlet_id]);
                    }
                }
                unset($l);
                $j['5205'] = -($j['1104'] ?? 0);
                $status = 'selesai';
                break;
            case 'permintaan/draf': // cabang meminta (outlet) ke dapur pusat/gudang (to_outlet): jadi transfer
                $t = StockDoc::create(['type' => 'transfer', 'no' => Counter::doc('TRF'), 'outlet_id' => $doc->to_outlet_id, 'to_outlet_id' => $doc->outlet_id, 'status' => 'draf', 'date' => $doc->date,
                    'items' => array_map(fn ($l) => ['id' => (string) Str::uuid7()] + $l, $items), 'note' => "Dari permintaan {$doc->no}", 'user_id' => Ctx::$user?->id]);
                $doc->meta = ['transfer_id' => $t->id, 'transfer_no' => $t->no];
                $status = 'selesai';
                break;
            case 'rusak/draf':
            case 'retur_beli/draf':
                foreach ($items as &$l) {
                    $l['value'] = -StockService::move($doc->outlet_id, self::prod($l), -self::base($l), $doc->type === 'rusak' ? 'rusak' : 'retur_beli', "rsk|{$l['id']}", ['batch_no' => $l['batch_no'] ?? null] + $ref);
                    $j['1104'] = ($j['1104'] ?? 0) - $l['value'];
                }
                unset($l);
                $j[$doc->type === 'rusak' ? '5205' : '2101'] = -$j['1104'];
                $status = 'selesai';
                break;
            case 'produksi/draf': // item = barang jadi; bahan dari resep
                foreach ($items as &$l) {
                    $p = self::prod($l);
                    if (! $p->track_stock || ! $p->components) {
                        throw new Fail("{$p->name} harus barang berstok yang punya resep.");
                    }
                    $q = self::base($l);
                    $v = 0;
                    foreach ($p->components as $i => $c) {
                        $cp = Product::find($c['product_id']) ?? throw new Fail('Bahan di resep sudah dihapus.');
                        foreach (StockService::explode($cp, Cart::mulDiv($q, (int) $c['qty_m'], 1000)) as $k => [$x, $xq]) {
                            $v -= StockService::move($doc->outlet_id, $x, -$xq, 'pakai', "prd|{$l['id']}|$i|$k", $ref);
                        }
                    }
                    $in = StockService::move($doc->outlet_id, $p, $q, 'hasil', "hsl|{$l['id']}", ['unit_cost' => Cart::mulDiv($v, 1000, $q), 'batch_no' => $l['batch_no'] ?? null, 'expires_on' => $l['expires_on'] ?? null] + $ref);
                    $l['value'] = $in;
                    $j['1104'] = ($j['1104'] ?? 0) + $in - $v;
                }
                unset($l);
                $j['5205'] = -($j['1104'] ?? 0);
                $status = 'selesai';
                break;
            case 'bongkar/draf': // satu barang dipecah: item pertama sumber, sisanya hasil
                $src = array_shift($items);
                $v = -StockService::move($doc->outlet_id, self::prod($src), -self::base($src), 'bongkar', "bkr|{$src['id']}", $ref);
                $share = Cart::allocate($v, array_map(fn ($l) => max(1, Cart::mulDiv(self::prod($l)->price ?: 1, self::base($l), 1000)), $items));
                foreach ($items as $i => $l) {
                    $q = self::base($l);
                    $in = StockService::move($doc->outlet_id, self::prod($l), $q, 'hasil', "bkr|{$l['id']}", ['unit_cost' => Cart::mulDiv($share[$i], 1000, $q)] + $ref);
                    $j['1104'] = ($j['1104'] ?? 0) + $in;
                }
                $j['1104'] = ($j['1104'] ?? 0) - $v;
                $j['5205'] = -$j['1104'];
                array_unshift($items, $src);
                $status = 'selesai';
                break;
            default:
                throw new Fail('Dokumen ini sudah selesai diproses.');
        }
        Books::post("dok|{$doc->id}|$status", Settings::today(Outlet::find($doc->outlet_id)), "{$doc->no}", $j, $doc->outlet_id, 'stock_doc', $doc->id);
        $doc->fill(['items' => $items, 'status' => $status])->save();

        return $doc;
    }

    private static function base(array $l): int
    {
        return Cart::mulDiv($l['qty_m'], $l['factor_m'] ?? 1000, 1000);
    }

    private static function prod(array $l): Product
    {
        return Product::find($l['product_id']) ?? throw new Fail("{$l['name']} sudah dihapus.");
    }
}
