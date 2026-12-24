<?php

namespace App\Services;

use App\Models\Product;
use App\Models\Serial;
use App\Models\Stock;
use App\Models\StockBatch;
use App\Models\StockMovement;
use App\Support\Ctx;
use App\Support\Fail;
use App\Support\Settings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class StockService
{
    /**
     * Satu-satunya jalan mengubah stok. Baris stok dikunci lalu ditambah, dan mutasinya punya kunci unik,
     * jadi beberapa kasir sekaligus tidak saling menimpa dan kiriman ulang tidak terhitung dua kali.
     *
     * @return int nilai mutasi (rupiah, bertanda)
     */
    public static function move(string $outletId, Product $p, int $qtyM, string $type, string $uniq, array $o = []): int
    {
        $uniq = Ctx::id().'|'.$uniq;
        if ($qtyM === 0) {
            return 0;
        }
        if ($old = StockMovement::where('uniq', $uniq)->first()) {
            return $old->value;
        }
        $now = now();
        DB::table('stocks')->insertOrIgnore(['id' => (string) Str::uuid7(), 'business_id' => Ctx::id(), 'outlet_id' => $outletId, 'product_id' => $p->id,
            'qty_m' => 0, 'avg_cost' => $p->cost, 'rev' => 0, 'created_at' => $now, 'updated_at' => $now]);
        $s = Stock::where('outlet_id', $outletId)->where('product_id', $p->id)->lockForUpdate()->first();
        $avg = $s->avg_cost;
        $cost = $o['unit_cost'] ?? null;
        if (Settings::for()['cost_method'] === 'fifo') {
            [$fifo, $avg] = CostMethod::layer($s, $qtyM, $cost, $o['at'] ?? $now);
            $value = $cost !== null || $qtyM > 0 ? ($qtyM < 0 ? -1 : 1) * Cart::mulDiv($cost ?? $s->avg_cost, abs($qtyM), 1000) : -$fifo;
            $cost ??= $qtyM < 0 ? Cart::mulDiv($fifo, 1000, -$qtyM) : $s->avg_cost;
        } elseif ($qtyM > 0 && $cost !== null) {
            $avg = $s->qty_m > 0 ? Cart::mulDiv(1, $s->qty_m * $s->avg_cost + $qtyM * $cost, $s->qty_m + $qtyM) : $cost;
        }
        $cost ??= $s->avg_cost;
        $value ??= ($qtyM < 0 ? -1 : 1) * Cart::mulDiv($cost, abs($qtyM), 1000);
        DB::table('stocks')->where('id', $s->id)->update(['qty_m' => DB::raw('qty_m + '.$qtyM), 'avg_cost' => $avg, 'rev' => Ctx::nextRev(Ctx::id()), 'updated_at' => $now]);
        StockMovement::create(['outlet_id' => $outletId, 'product_id' => $p->id, 'type' => $type, 'qty_m' => $qtyM, 'unit_cost' => $cost, 'value' => $value,
            'balance_m' => $s->qty_m + $qtyM, 'ref_type' => $o['ref_type'] ?? null, 'ref_id' => $o['ref_id'] ?? null, 'uniq' => $uniq,
            'note' => $o['note'] ?? null, 'user_id' => Ctx::$user?->id, 'moved_at' => $o['at'] ?? $now]);
        if ($p->track_batch) {
            self::batches($outletId, $p, $qtyM, $o);
        }
        if ($qtyM < 0 && $p->min_stock_m > 0 && $s->qty_m > $p->min_stock_m && $s->qty_m + $qtyM <= $p->min_stock_m) {
            Hooks::fire('stok.tipis', ['product_id' => $p->id, 'name' => $p->name, 'outlet_id' => $outletId, 'qty' => ($s->qty_m + $qtyM) / 1000]);
        }

        return $value;
    }

    /** Barang keluar mengambil batch yang paling cepat kedaluwarsa. */
    private static function batches(string $outletId, Product $p, int $qtyM, array $o): void
    {
        if ($qtyM > 0 || ! empty($o['batch_no'])) {
            $b = StockBatch::firstOrCreate(['outlet_id' => $outletId, 'product_id' => $p->id, 'batch_no' => $o['batch_no'] ?? 'UMUM'], ['expires_on' => $o['expires_on'] ?? null]);
            $b->increment('qty_m', $qtyM);
            if (! empty($o['expires_on']) && ! $b->expires_on) {
                $b->update(['expires_on' => $o['expires_on']]);
            }

            return;
        }
        $left = -$qtyM;
        $rows = StockBatch::where('outlet_id', $outletId)->where('product_id', $p->id)->where('qty_m', '>', 0)
            ->orderByRaw('expires_on is null')->orderBy('expires_on')->lockForUpdate()->get();
        foreach ($rows as $b) {
            $take = min($left, $b->qty_m);
            $b->decrement('qty_m', $take);
            if (($left -= $take) <= 0) {
                break;
            }
        }
    }

    /**
     * Bahan yang benar-benar berkurang untuk satu penjualan. Barang berstok berkurang sendiri;
     * barang tanpa stok dengan resep/paket mengurangi isinya.
     *
     * @return array<int,array{0:Product,1:int}>
     */
    public static function explode(Product $p, int $qtyM, int $depth = 0): array
    {
        if ($p->track_stock) {
            return [[$p, $qtyM]];
        }
        if ($depth > 5) {
            throw new Fail("Resep {$p->name} berputar ke dirinya sendiri.");
        }
        $out = [];
        foreach ($p->components ?? [] as $c) {
            if ($child = Product::find($c['product_id'])) {
                array_push($out, ...self::explode($child, Cart::mulDiv($qtyM, (int) $c['qty_m'], 1000), $depth + 1));
            }
        }

        return $out;
    }

    /** Keluarkan stok untuk satu baris penjualan. @return array{0:int,1:array<string,int>,2:bool} [hpp, jurnal kredit, minus] */
    public static function sell(string $outletId, Product $p, int $qtyM, array $modifiers, string $uniq, array $o): array
    {
        $parts = self::explode($p, $qtyM);
        foreach ($modifiers as $m) {
            if (! empty($m['product_id']) && ! empty($m['qty_m']) && ($mp = Product::find($m['product_id']))) {
                array_push($parts, ...self::explode($mp, Cart::mulDiv($qtyM, (int) $m['qty_m'] * (int) ($m['qty'] ?? 1), 1000)));
            }
        }
        $cogs = 0;
        $credit = [];
        $minus = false;
        if (! $parts && $p->cost > 0) {
            $cogs = Cart::mulDiv($p->cost, $qtyM, 1000);
            $credit[$p->consignor_id ? '2109' : '2108'] = -$cogs;
        }
        foreach ($parts as $i => [$x, $q]) {
            if ($x->consignor_id) {
                self::move($outletId, $x, -$q, 'jual', "$uniq|$i", ['unit_cost' => 0] + $o);
                $v = Cart::mulDiv($x->cost, $q, 1000);
                $credit['2109'] = ($credit['2109'] ?? 0) - $v;
            } else {
                $v = -self::move($outletId, $x, -$q, 'jual', "$uniq|$i", $o);
                $credit['1104'] = ($credit['1104'] ?? 0) - $v;
            }
            $cogs += $v;
            $minus = $minus || Stock::where('outlet_id', $outletId)->where('product_id', $x->id)->value('qty_m') < 0;
        }

        return [$cogs, $credit, $minus];
    }

    /** Kembalikan stok sebagian ($num/$den) dari mutasi penjualan satu baris, ke outlet penerima retur bila berbeda. @return int nilai persediaan yang kembali */
    public static function restore(string $saleUniq, int $num, int $den, string $uniq, array $o, ?string $outletId = null): int
    {
        $value = 0;
        $rows = StockMovement::where('uniq', 'like', Ctx::id().'|'.$saleUniq.'|%')->where('type', 'jual')->orderBy('uniq')->get();
        foreach ($rows as $i => $m) {
            $q = Cart::mulDiv(-$m->qty_m, $num, $den);
            $p = Product::withTrashed()->find($m->product_id);
            if ($p && $q > 0) {
                $value += self::move($outletId ?? $m->outlet_id, $p, $q, 'retur', "$uniq|$i", ['unit_cost' => $m->unit_cost] + $o);
            }
        }

        return $value;
    }

    public static function sellSerials(Product $p, string $outletId, array $serials, string $orderId): void
    {
        foreach ($serials as $s) {
            $row = Serial::where('product_id', $p->id)->where('serial', $s)->lockForUpdate()->first();
            if (! $row) {
                $row = new Serial(['product_id' => $p->id, 'outlet_id' => $outletId, 'serial' => $s]);
            } elseif ($row->status === 'terjual' && $row->order_id !== $orderId) {
                throw new Fail("Nomor seri $s sudah terjual di transaksi lain.");
            }
            $row->fill(['status' => 'terjual', 'order_id' => $orderId])->save();
        }
    }

    public static function addSerials(Product $p, string $outletId, array $serials): void
    {
        foreach (array_unique(array_filter(array_map('trim', $serials))) as $s) {
            Serial::firstOrCreate(['product_id' => $p->id, 'serial' => $s], ['outlet_id' => $outletId, 'status' => 'ada']);
        }
    }
}
