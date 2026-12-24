<?php

namespace App\Services;

/** Promo otomatis dan pemilihan harga. Kembarannya: web/src/lib/promo.ts */
class Promos
{
    /** Harga satuan paling khusus: tingkat harga, lalu outlet, lalu jumlah minimal terbesar. */
    public static function price(array $p, ?string $outletId, ?string $levelId, int $qtyM, ?array $unit = null): int
    {
        if ($unit && (int) ($unit['price'] ?? 0) > 0) {
            return (int) $unit['price'];
        }
        $factor = (int) ($unit['factor_m'] ?? 1000);
        $qty = Cart::mulDiv($qtyM, $factor, 1000);
        $best = null;
        $bestScore = -1;
        foreach ($p['prices'] ?? [] as $r) {
            $lv = $r['level_id'] ?? null;
            $ot = $r['outlet_id'] ?? null;
            $min = (int) ($r['min_qty_m'] ?? 0);
            if (($lv && $lv !== $levelId) || ($ot && $ot !== $outletId) || $min > $qty) {
                continue;
            }
            $score = ($lv ? 4 : 0) * 1_000_000_000 + ($ot ? 2 : 0) * 1_000_000_000 + $min;
            if ($score > $bestScore) {
                $best = (int) $r['price'];
                $bestScore = $score;
            }
        }
        $price = $best ?? (int) $p['price'];

        return $factor === 1000 ? $price : Cart::mulDiv($price, $factor, 1000);
    }

    /** @param array $c {outlet_id, channel, customer:{tier_id,birthday}|null, date:'Y-m-d', time:'HH:MM', dow:0-6 (0=Minggu)} */
    public static function active(array $p, array $c): bool
    {
        $cust = $c['customer'] ?? null;
        $has = fn ($k) => ! empty($p[$k]);
        if (isset($p['active']) && ! $p['active']) {
            return false;
        }
        if ($has('outlet_ids') && ! in_array($c['outlet_id'], $p['outlet_ids'], true)) {
            return false;
        }
        if ($has('channels') && ! in_array($c['channel'], $p['channels'], true)) {
            return false;
        }
        if ($has('members_only') && ! $cust) {
            return false;
        }
        if ($has('tier_ids') && (! $cust || ! in_array($cust['tier_id'] ?? null, $p['tier_ids'], true))) {
            return false;
        }
        if ($has('birthday_only') && (! $cust || empty($cust['birthday']) || substr($cust['birthday'], 5, 5) !== substr($c['date'], 5, 5))) {
            return false;
        }
        if (($has('starts_on') && $c['date'] < substr($p['starts_on'], 0, 10)) || ($has('ends_on') && $c['date'] > substr($p['ends_on'], 0, 10))) {
            return false;
        }
        if ($has('days') && ! in_array((int) $c['dow'], array_map('intval', $p['days']), true)) {
            return false;
        }
        if ($has('time_from') && $has('time_to')) {
            $t = $c['time'];
            $in = $p['time_from'] <= $p['time_to'] ? ($t >= $p['time_from'] && $t < $p['time_to']) : ($t >= $p['time_from'] || $t < $p['time_to']);
            if (! $in) {
                return false;
            }
        }

        return true;
    }

    /** @return array<string,array{promo_id:string,amount:int}> per id baris. Satu baris hanya kena satu promo, yang potongannya terbesar. */
    public static function apply(array $lines, array $promos, array $c): array
    {
        $free = [];
        foreach ($lines as $l) {
            if (empty($l['voided']) && empty($l['discount']['value'])) {
                $free[$l['id']] = $l;
            }
        }
        $list = array_values(array_filter($promos, fn ($p) => self::active($p, $c)));
        $out = [];
        while ($list && $free) {
            $bestI = null;
            $bestSum = 0;
            $bestMap = [];
            foreach ($list as $i => $p) {
                $map = self::evaluate($p, array_values($free));
                $sum = array_sum($map);
                if ($sum > $bestSum || ($sum === $bestSum && $sum > 0 && strcmp($p['id'], $list[$bestI]['id']) < 0)) {
                    [$bestI, $bestSum, $bestMap] = [$i, $sum, $map];
                }
            }
            if ($bestI === null) {
                break;
            }
            foreach ($bestMap as $id => $amt) {
                if ($amt > 0) {
                    $out[$id] = ['promo_id' => $list[$bestI]['id'], 'amount' => $amt];
                    unset($free[$id]);
                }
            }
            array_splice($list, $bestI, 1);
        }

        return $out;
    }

    private static function evaluate(array $p, array $lines): array
    {
        $prod = $p['product_ids'] ?? [];
        $cat = $p['category_ids'] ?? [];
        $el = [];
        $sum = $qty = 0;
        foreach ($lines as $l) {
            $hit = (! $prod && ! $cat) || in_array($l['product_id'] ?? null, $prod ?: [], true)
                || in_array($l['parent_id'] ?? '-', $prod ?: [], true) || in_array($l['category_id'] ?? '-', $cat ?: [], true);
            if (! $hit) {
                continue;
            }
            $u = Cart::unitPrice($l);
            $g = Cart::mulDiv($u, (int) $l['qty_m'], 1000);
            $el[] = ['id' => $l['id'], 'u' => $u, 'q' => (int) $l['qty_m'], 'g' => $g];
            $sum += $g;
            $qty += (int) $l['qty_m'];
        }
        if (! $el || $sum < (int) ($p['min_total'] ?? 0)) {
            return [];
        }
        $v = (int) $p['value'];
        $min = (int) ($p['min_qty_m'] ?? 0);
        $map = [];
        if ($p['type'] === 'beli_gratis') {
            $freeQ = (int) ($p['free_qty_m'] ?? 0);
            if ($min <= 0 || $freeQ <= 0) {
                return [];
            }
            $left = intdiv($qty, $min + $freeQ) * $freeQ;
            $ord = $el;
            usort($ord, fn ($a, $b) => $a['u'] <=> $b['u'] ?: strcmp($a['id'], $b['id']));
            foreach ($ord as $e) {
                $q = min($left, $e['q']);
                if ($q <= 0) {
                    break;
                }
                $map[$e['id']] = Cart::mulDiv($e['u'], $q, 1000);
                $left -= $q;
            }

            return $map;
        }
        if ($qty < $min) {
            return [];
        }
        foreach ($el as $e) {
            $map[$e['id']] = match ($p['type']) {
                'persen' => Cart::mulDiv($e['g'], min($v, 10000), 10000),
                'nominal' => min($e['g'], Cart::mulDiv($v, $e['q'], 1000)),
                'harga' => max(0, $e['g'] - Cart::mulDiv($v, $e['q'], 1000)),
                default => 0,
            };
        }
        $cap = (int) ($p['max_discount'] ?? 0);
        $tot = array_sum($map);
        if ($cap > 0 && $tot > $cap) {
            $map = array_combine(array_keys($map), Cart::allocate($cap, array_values($map)));
        }

        return $map;
    }
}
