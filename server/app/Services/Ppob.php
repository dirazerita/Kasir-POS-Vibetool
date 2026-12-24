<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PpobTx;
use App\Models\Product;
use App\Support\Audit;
use App\Support\Ctx;
use App\Support\Fail;
use App\Support\Settings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Pulsa, token listrik, dan tagihan. Pembelian ke penyedia hanya terjadi sesudah penjualannya tersimpan lunas,
 * dengan nomor unik per baris, jadi kiriman ulang tidak pernah membeli dua kali.
 */
class Ppob
{
    private static function mode(): array
    {
        $s = Settings::for();
        $p = $s['ppob_provider'];
        $real = ! Ctx::business()->is_demo;
        if ($p === 'demo' && $real) {
            throw new Fail('PPOB simulasi hanya ada di usaha contoh.');
        }

        return [$p, $p === 'demo' || $s['ppob_sandbox'], $real];
    }

    public static function auto(?Product $p): bool
    {
        return $p && $p->type === 'ppob' && $p->ppob_sku && Settings::for()['ppob_provider'];
    }

    public static function no(string $s): string
    {
        $s = preg_replace('/[^A-Za-z0-9.@_|\-]/', '', $s);

        return strlen($s) >= 4 && strlen($s) <= 60 ? $s : throw new Fail('Nomor tujuan tidak sah.');
    }

    /** Cek nama atau tagihan sebelum pelanggan membayar. */
    public static function inquiry(Product $p, string $no): array
    {
        self::auto($p) || throw new Fail('Produk ini belum disambungkan ke penyedia PPOB.');
        [$prov, $test] = self::mode();
        $no = self::no($no);
        if ($p->ppob_kind !== 'pascabayar') {
            $name = $prov === 'demo' ? 'PELANGGAN CONTOH' : (str_starts_with(strtolower($p->ppob_sku), 'pln') ? (new Digiflazz($test))->plnName($no) : null);

            return ['name' => $name, 'customer_no' => $no];
        }
        $ref = 'KVP'.strtoupper(Str::random(17));
        $r = $prov === 'demo' ? ['status' => 'sukses', 'name' => 'PELANGGAN CONTOH', 'cost' => 152500, 'sell' => 155000, 'message' => ''] : (new Digiflazz($test))->inquiry($ref, $p->ppob_sku, $no);
        $r['status'] === 'sukses' || throw new Fail('Tagihan tidak ditemukan: '.($r['message'] ?: 'periksa nomornya'));
        // Harga jual = nilai yang ditarik penyedia ditambah biaya layanan toko.
        $price = $r['cost'] + $p->price;
        Cache::put('ppob|'.Ctx::id()."|$ref", ['product_id' => $p->id, 'customer_no' => $no, 'cost' => $r['cost'], 'price' => $price, 'name' => $r['name']], now()->addHours(20));

        return ['ref' => $ref, 'name' => $r['name'], 'customer_no' => $no, 'bill' => $r['cost'], 'price' => $price];
    }

    /** Dipanggil di dalam transaksi penjualan. */
    public static function attach(Order $o, OrderItem $it, Product $p): void
    {
        if (! self::auto($p)) {
            return;
        }
        [$prov, $test, $real] = self::mode();
        if ($test && $real) {
            throw new Fail('PPOB masih mode uji. Matikan mode ujinya di Pengaturan sebelum menjual.');
        }
        $it->qty_m === 1000 || throw new Fail("{$it->name}: satu baris untuk satu nomor.");
        $no = self::no((string) ($it->meta['customer_no'] ?? ''));
        $ref = 'KV'.strtoupper(substr(hash('sha256', $o->business_id.$it->id), 0, 22));
        if ($p->ppob_kind === 'pascabayar') {
            $ref = (string) ($it->meta['ppob_ref'] ?? '');
            $q = Cache::get('ppob|'.Ctx::id()."|$ref") ?? throw new Fail("{$it->name}: tagihannya perlu dicek ulang.");
            if ($q['product_id'] !== $p->id || $q['customer_no'] !== $no || $it->price < $q['price']) {
                throw new Fail("{$it->name}: nilai tagihan berubah. Cek ulang.");
            }
            if (PpobTx::where('ref_id', $ref)->where('order_item_id', '!=', $it->id)->exists()) {
                throw new Fail("{$it->name}: tagihan ini sudah pernah dibayar. Cek ulang.");
            }
        } elseif ($it->price < $p->cost) {
            throw new Fail("{$it->name} dijual di bawah harga beli.");
        }
        PpobTx::firstOrCreate(['order_item_id' => $it->id], ['outlet_id' => $o->outlet_id, 'order_id' => $o->id, 'provider' => $prov, 'kind' => $p->ppob_kind ?? 'prabayar', 'sku' => $p->ppob_sku, 'customer_no' => $no,
            'ref_id' => $ref, 'status' => 'antre', 'price' => $it->price, 'cost' => (int) $it->cogs, 'next_at' => now()]);
    }

    /** Beli atau tanyakan statusnya. Panggilan ke penyedia terjadi di luar transaksi database. */
    public static function run(PpobTx $t): PpobTx
    {
        $first = false;
        $t = DB::transaction(function () use ($t, &$first) {
            $t = PpobTx::lockForUpdate()->find($t->id);
            if (! in_array($t->status, ['antre', 'menunggu'], true) || ($t->next_at && $t->next_at->isFuture())) {
                return $t;
            }
            if ($t->status === 'antre' && Order::whereKey($t->order_id)->value('status') !== 'selesai') {
                $t->update(['status' => 'gagal', 'message' => 'Penjualannya dibatalkan, tidak dibeli.']);

                return $t;
            }
            $first = $t->status === 'antre';
            // Ditandai lebih dulu: bila server mati di tengah jalan, langkah berikutnya bertanya, bukan membeli lagi.
            $t->update(['status' => 'menunggu', 'attempts' => $t->attempts + 1, 'next_at' => now()->addSeconds($t->attempts < 5 ? 65 : 600)]);

            return $t->setAttribute('_go', true);
        });
        if (! $t->getAttribute('_go')) {
            return $t;
        }
        unset($t->_go);
        if ($t->provider === 'demo') {
            $end = substr($t->customer_no, -1);
            $r = $end === '0' ? ['status' => 'gagal', 'message' => 'Simulasi: nomor salah', 'sn' => null, 'cost' => 0]
                : ($end === '9' && $first ? ['status' => 'menunggu', 'message' => 'Simulasi: diproses', 'sn' => null, 'cost' => 0] : ['status' => 'sukses', 'message' => 'Simulasi', 'sn' => 'SIMULASI-'.strtoupper(substr($t->ref_id, -8)), 'cost' => $t->cost]);
        } else {
            [, $test] = self::mode();
            $g = new Digiflazz($test);
            $r = $first ? $g->buy($t->ref_id, $t->sku, $t->customer_no, $t->kind, $t->price) : $g->status($t->ref_id, $t->sku, $t->customer_no, $t->kind);
        }

        return self::settle($t, $r);
    }

    public static function settle(PpobTx $t, array $r): PpobTx
    {
        return DB::transaction(function () use ($t, $r) {
            Ctx::clearRev();
            $t = PpobTx::lockForUpdate()->find($t->id);
            if (in_array($t->status, ['sukses', 'gagal'], true)) {
                return $t;
            }
            $t->fill(['status' => $r['status'], 'message' => $r['message'] ?: $t->message, 'sn' => $r['sn'] ?? $t->sn]);
            $it = OrderItem::find($t->order_item_id);
            $o = Order::lockForUpdate()->find($t->order_id);
            if ($r['status'] === 'sukses' && $r['cost'] > 0 && $r['cost'] !== $t->cost && $it) {
                // Harga penyedia saat membeli bisa berbeda dari harga di daftar; HPP mengikuti yang benar-benar ditarik.
                $diff = $r['cost'] - $t->cost;
                Books::post("ppob|{$t->id}", Settings::today(\App\Models\Outlet::find($t->outlet_id)), "Harga PPOB {$it->name}", ['5101' => $diff, '2108' => -$diff], $t->outlet_id, 'ppob', $t->id);
                $it->cogs += $diff;
                $o->cogs += $diff;
                $t->cost = $r['cost'];
            }
            $t->save();
            if ($it) {
                $it->meta = array_merge($it->meta ?? [], ['ppob' => $t->status, 'sn' => $t->sn, 'customer_no' => $t->customer_no] + ($t->status === 'gagal' ? ['ppob_why' => $t->message] : []));
                $it->save();
                $o->rev = 0;
                $o->save();
            }
            if ($t->status === 'gagal') {
                Audit::log('ppob_gagal', ($it?->name ?? 'PPOB')." untuk {$t->customer_no} di {$o?->no} gagal: ".($t->message ?: 'tanpa keterangan').'. Kembalikan uang pelanggan lewat Retur.', ['outlet_id' => $t->outlet_id, 'subject_type' => 'order', 'subject_id' => $t->order_id, 'warn' => true]);
            }

            return $t;
        });
    }

    /** Yang sudah terkirim ke pelanggan tidak bisa ditarik kembali. */
    public static function guard(Order $o, ?array $itemIds = null): void
    {
        $q = PpobTx::where('order_id', $o->id)->whereIn('status', ['sukses', 'menunggu']);
        $itemIds !== null && $q->whereIn('order_item_id', $itemIds);
        if ($t = $q->first()) {
            throw new Fail($t->status === 'sukses' ? "Pulsa atau tagihan untuk {$t->customer_no} sudah terkirim, tidak bisa dibatalkan." : "Pembelian untuk {$t->customer_no} masih diproses. Tunggu hasilnya dulu.");
        }
        PpobTx::where('order_id', $o->id)->where('status', 'antre')->when($itemIds !== null, fn ($q) => $q->whereIn('order_item_id', $itemIds))->update(['status' => 'gagal', 'message' => 'Dibatalkan sebelum dibeli']);
    }
}
