<?php

namespace App\Services;

use App\Support\Fail;

/**
 * Mesin hitung. Kembarannya ada di web/src/lib/cart.ts dan keduanya diuji dengan shared/uji-hitung.json.
 * Semua bilangan bulat: rupiah, per-seribu untuk jumlah, basis poin untuk persen.
 */
class Cart
{
    public const MAX = 3_000_000_000;

    /** a*b/c dibulatkan ke terdekat (setengah ke atas), a, b >= 0. */
    public static function mulDiv(int $a, int $b, int $c): int
    {
        return $c === 0 ? 0 : intdiv($a * $b + intdiv($c, 2), $c);
    }

    /** Bagi $amount menurut bobot, jumlahnya selalu tepat (sisa terbesar dulu, lalu urutan baris). */
    public static function allocate(int $amount, array $weights): array
    {
        $sum = array_sum($weights);
        $out = array_fill(0, count($weights), 0);
        if ($sum <= 0 || $amount === 0) {
            return $out;
        }
        $rem = [];
        $used = 0;
        foreach ($weights as $i => $w) {
            $out[$i] = intdiv($amount * $w, $sum);
            $rem[$i] = ($amount * $w) % $sum;
            $used += $out[$i];
        }
        $order = array_keys($weights);
        usort($order, fn ($x, $y) => $rem[$y] <=> $rem[$x] ?: $x <=> $y);
        for ($k = 0; $k < $amount - $used; $k++) {
            $out[$order[$k]]++;
        }

        return $out;
    }

    public static function roundCash(int $total, int $step, string $mode): int
    {
        if ($step <= 1) {
            return 0;
        }
        $r = $total % $step;
        if ($r === 0) {
            return 0;
        }

        return match ($mode) {
            'down' => -$r,
            'up' => $step - $r,
            default => $r * 2 >= $step ? $step - $r : -$r,
        };
    }

    public static function unitPrice(array $line): int
    {
        $p = (int) $line['price'];
        foreach ($line['modifiers'] ?? [] as $m) {
            $p += (int) ($m['price'] ?? 0) * (int) ($m['qty'] ?? 1);
        }

        return $p;
    }

    public static function calc(array $o): array
    {
        $cfg = ($o['cfg'] ?? []) + ['tax_bp' => 0, 'tax_inclusive' => false, 'service_bp' => 0, 'service_base' => 'after', 'round_to' => 0, 'round_mode' => 'nearest'];
        $lines = array_values(array_filter($o['lines'] ?? [], fn ($l) => empty($l['voided'])));
        $gross = $itemDisc = $net = [];
        foreach ($lines as $i => $l) {
            $unit = self::unitPrice($l);
            $qty = (int) $l['qty_m'];
            if ($unit < 0 || $qty < 0 || $unit > self::MAX || $qty > 100_000_000 || $unit * $qty > self::MAX * 1000) {
                throw new Fail('Nilai barang di luar batas.');
            }
            $gross[$i] = self::mulDiv($unit, $qty, 1000);
            $d = 0;
            if (! empty($l['discount']['value'])) {
                $v = max(0, (int) $l['discount']['value']);
                $d = ($l['discount']['type'] ?? '') === 'pct' ? self::mulDiv($gross[$i], min($v, 10000), 10000) : min($v, $gross[$i]);
            }
            $d += min(max(0, (int) ($l['promo_amount'] ?? 0)), $gross[$i] - $d);
            $itemDisc[$i] = $d;
            $net[$i] = $gross[$i] - $d;
        }
        $sumNet = array_sum($net);
        if (array_sum($gross) > self::MAX) {
            throw new Fail('Nilai transaksi melebihi Rp 3 miliar.');
        }
        $manual = 0;
        if (! empty($o['discount']['value'])) {
            $v = max(0, (int) $o['discount']['value']);
            $manual = ($o['discount']['type'] ?? '') === 'pct' ? self::mulDiv($sumNet, min($v, 10000), 10000) : min($v, $sumNet);
        }
        $voucher = min(max(0, (int) ($o['voucher_amount'] ?? 0)), $sumNet - $manual);
        $points = min(max(0, (int) ($o['points_amount'] ?? 0)), $sumNet - $manual - $voucher);
        $orderDisc = $manual + $voucher + $points;
        $od = self::allocate($orderDisc, $net);
        $base = [];
        foreach ($net as $i => $n) {
            $base[$i] = $n - $od[$i];
        }
        $sBase = $cfg['service_base'] === 'before' ? $gross : $base;
        $service = self::mulDiv(array_sum($sBase), (int) $cfg['service_bp'], 10000);
        $sv = self::allocate($service, $sBase);
        $service = array_sum($sv);
        $taxable = [];
        foreach ($base as $i => $b) {
            $taxable[$i] = empty($lines[$i]['tax_exempt']) ? $b + $sv[$i] : 0;
        }
        $bp = (int) $cfg['tax_bp'];
        $incl = (bool) $cfg['tax_inclusive'];
        $tax = self::mulDiv(array_sum($taxable), $bp, $incl ? 10000 + $bp : 10000);
        $tx = self::allocate($tax, $taxable);
        $tax = array_sum($tx);
        $out = [];
        $sum = 0;
        foreach ($lines as $i => $l) {
            $t = $base[$i] + $sv[$i] + ($incl ? 0 : $tx[$i]);
            $sum += $t;
            $out[] = ['id' => $l['id'] ?? null, 'gross' => $gross[$i], 'item_discount' => $itemDisc[$i], 'order_discount' => $od[$i],
                'net' => $base[$i], 'service' => $sv[$i], 'tax' => $tx[$i], 'total' => $t];
        }
        $delivery = max(0, (int) ($o['delivery_fee'] ?? 0));
        $tip = max(0, (int) ($o['tip'] ?? 0));
        $total = $sum + $delivery + $tip;
        $rounding = ! empty($o['cash_rounding']) ? self::roundCash($total, (int) $cfg['round_to'], (string) $cfg['round_mode']) : 0;

        return [
            'lines' => $out,
            'gross' => array_sum($gross),
            'item_discount' => array_sum($itemDisc),
            'manual_discount' => $manual,
            'voucher_amount' => $voucher,
            'points_amount' => $points,
            'order_discount' => $orderDisc,
            'net' => array_sum($base),
            'service' => $service,
            'tax' => $tax,
            'delivery_fee' => $delivery,
            'tip' => $tip,
            'rounding' => $rounding,
            'total' => $total + $rounding,
        ];
    }

    /** Nilai pengembalian untuk $qty dari satu baris, setelah $done dikembalikan. Jumlah seluruhnya selalu tepat. */
    public static function refundPart(int $lineTotal, int $lineQty, int $done, int $qty): int
    {
        return self::mulDiv($lineTotal, $done + $qty, $lineQty) - self::mulDiv($lineTotal, $done, $lineQty);
    }
}
