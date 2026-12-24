<?php

namespace App\Services;

use App\Models\Stock;
use App\Models\StockLayer;
use App\Support\Audit;
use App\Support\Ctx;
use App\Support\Fail;
use App\Support\Settings;
use Illuminate\Support\Facades\DB;

/**
 * HPP rata-rata bergerak atau FIFO. Penggantian cara hanya berlaku untuk barang keluar sesudahnya:
 * HPP penjualan lama tersimpan di barisnya dan di jurnal, dan tidak pernah dihitung ulang.
 */
class CostMethod
{
    /** Catat satu mutasi ke lapisan harga. @return array{0:int,1:int} [nilai barang keluar, harga rata-rata sisa] */
    public static function layer(Stock $s, int $qtyM, ?int $cost, $at): array
    {
        $rows = StockLayer::where('outlet_id', $s->outlet_id)->where('product_id', $s->product_id)->orderBy('received_at')->orderBy('id')->lockForUpdate()->get();
        $have = (int) $rows->sum('qty_m');
        $want = max(0, $s->qty_m);
        // Penjaga: mutasi yang terjadi tepat saat cara hitung diganti bisa membuat lapisan berbeda dengan stok.
        if ($have < $want) {
            $rows->push(self::add($s, $want - $have, $s->avg_cost, $at));
        } elseif ($have > $want) {
            self::take($rows, $have - $want);
        }
        $value = 0;
        if ($qtyM > 0) {
            // Barang yang sudah terlanjur dijual minus ditutup dulu, sisanya menjadi lapisan baru.
            $in = min($qtyM, max(0, $s->qty_m + $qtyM));
            $in > 0 && $rows->push(self::add($s, $in, $cost ?? $s->avg_cost, $at));
        } else {
            [$value, $left, $last] = self::take($rows, -$qtyM);
            // Lebih dari yang tercatat: sisanya memakai harga terakhir yang diketahui.
            $value += Cart::mulDiv($last ?? $s->avg_cost, $left, 1000);
        }
        $rows = $rows->where('qty_m', '>', 0);
        $q = (int) $rows->sum('qty_m');

        return [$value, $q > 0 ? Cart::mulDiv(1, (int) $rows->sum(fn ($r) => $r->qty_m * $r->unit_cost), $q) : ($last ?? $cost ?? $s->avg_cost)];
    }

    private static function add(Stock $s, int $q, int $cost, $at): StockLayer
    {
        return StockLayer::create(['outlet_id' => $s->outlet_id, 'product_id' => $s->product_id, 'qty_m' => $q, 'unit_cost' => $cost, 'received_at' => $at]);
    }

    /** @return array{0:int,1:int,2:?int} [nilai, jumlah yang tidak tertutup lapisan, harga lapisan terakhir] */
    private static function take($rows, int $q): array
    {
        $value = 0;
        $last = null;
        foreach ($rows as $r) {
            if ($q <= 0) {
                break;
            }
            if ($r->qty_m <= 0) {
                continue;
            }
            $n = min($q, $r->qty_m);
            $value += Cart::mulDiv($r->unit_cost, $n, 1000);
            $last = $r->unit_cost;
            $q -= $n;
            $r->qty_m -= $n;
            $r->qty_m > 0 ? $r->save() : $r->delete();
        }

        return [$value, $q, $last];
    }

    public static function switch(string $to): array
    {
        in_array($to, ['rata', 'fifo'], true) || throw new Fail('Cara hitung HPP tidak dikenal.');

        return DB::transaction(function () use ($to) {
            $b = \App\Models\Business::lockForUpdate()->find(Ctx::id());
            $now = $b->settings['cost_method'] ?? 'rata';
            if ($now === $to) {
                return ['cost_method' => $to, 'since' => $b->settings['cost_method_since'] ?? null];
            }
            StockLayer::query()->delete();
            if ($to === 'fifo') {
                // Stok yang ada menjadi lapisan pertama dengan harga rata-ratanya, jadi nilai persediaan tidak berubah.
                foreach (Stock::where('qty_m', '>', 0)->lockForUpdate()->get() as $s) {
                    self::add($s, $s->qty_m, $s->avg_cost, now());
                }
            }
            $at = now()->toIso8601ZuluString();
            $b->settings = array_merge($b->settings ?? [], ['cost_method' => $to, 'cost_method_since' => $at]);
            $b->save();
            Ctx::business()->refresh();
            Audit::log('pengaturan', 'Cara hitung HPP diganti dari '.($now === 'fifo' ? 'FIFO' : 'rata-rata').' ke '.($to === 'fifo' ? 'FIFO' : 'rata-rata').'. Laporan laba yang lama tidak berubah.', ['warn' => true]);

            return ['cost_method' => $to, 'since' => $at];
        });
    }
}
