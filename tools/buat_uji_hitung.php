<?php

// Membuat shared/uji-hitung.json: contoh acak dari mesin PHP yang harus dijawab sama oleh mesin TypeScript.
// Contoh "tetap" ditulis tangan di shared/uji-hitung-tetap.json dan diuji di kedua sisi.
require __DIR__.'/../server/vendor/autoload.php';
use App\Services\Cart;
use App\Services\Promos;

mt_srand(20261224);
$out = ['hitung' => [], 'promo' => []];
for ($i = 0; $i < 160; $i++) {
    $lines = [];
    for ($j = 0, $n = mt_rand(1, 7); $j < $n; $j++) {
        $lines[] = ['id' => "b$j", 'qty_m' => mt_rand(0, 3) ? mt_rand(1, 12) * 1000 : mt_rand(1, 9999), 'price' => mt_rand(0, 4) ? mt_rand(1, 400) * 500 : mt_rand(1, 90000000),
            'modifiers' => mt_rand(0, 2) ? [] : [['name' => 'x', 'price' => mt_rand(0, 12) * 500, 'qty' => mt_rand(1, 3)]],
            'discount' => mt_rand(0, 3) ? null : ['type' => mt_rand(0, 1) ? 'pct' : 'amt', 'value' => mt_rand(1, 9999)], 'promo_amount' => mt_rand(0, 4) ? 0 : mt_rand(1, 20000),
            'tax_exempt' => mt_rand(0, 6) === 0, 'voided' => mt_rand(0, 9) === 0];
    }
    $in = ['lines' => $lines, 'cfg' => ['tax_bp' => [0, 1000, 1100, 1200, 750][mt_rand(0, 4)], 'tax_inclusive' => (bool) mt_rand(0, 1), 'service_bp' => [0, 500, 750, 1000][mt_rand(0, 3)], 'service_base' => mt_rand(0, 1) ? 'after' : 'before',
        'round_to' => [0, 100, 500, 1000][mt_rand(0, 3)], 'round_mode' => ['nearest', 'down', 'up'][mt_rand(0, 2)]],
        'discount' => mt_rand(0, 2) ? null : ['type' => mt_rand(0, 1) ? 'pct' : 'amt', 'value' => mt_rand(1, 12000)], 'voucher_amount' => mt_rand(0, 3) ? 0 : mt_rand(1, 50000), 'points_amount' => mt_rand(0, 4) ? 0 : mt_rand(1, 200) * 100,
        'delivery_fee' => mt_rand(0, 3) ? 0 : 12000, 'tip' => mt_rand(0, 5) ? 0 : 5000, 'cash_rounding' => (bool) mt_rand(0, 1)];
    $out['hitung'][] = ['in' => $in, 'out' => Cart::calc($in)];
}
for ($i = 0; $i < 110; $i++) {
    $lines = [];
    for ($j = 0, $n = mt_rand(1, 6); $j < $n; $j++) {
        $lines[] = ['id' => "b$j", 'product_id' => 'p'.mt_rand(1, 5), 'parent_id' => mt_rand(0, 4) ? null : 'p9', 'category_id' => 'k'.mt_rand(1, 3), 'qty_m' => mt_rand(1, 8) * 1000, 'price' => mt_rand(1, 80) * 1000, 'modifiers' => [], 'discount' => mt_rand(0, 6) ? null : ['type' => 'amt', 'value' => 500]];
    }
    $pr = [];
    for ($j = 0, $n = mt_rand(1, 4); $j < $n; $j++) {
        $t = ['persen', 'nominal', 'harga', 'beli_gratis'][mt_rand(0, 3)];
        $pr[] = ['id' => "r$j", 'type' => $t, 'value' => $t === 'persen' ? mt_rand(1, 60) * 100 : mt_rand(1, 40) * 500, 'max_discount' => mt_rand(0, 2) ? 0 : mt_rand(1, 40) * 1000, 'min_total' => mt_rand(0, 2) ? 0 : mt_rand(1, 200) * 1000, 'min_qty_m' => $t === 'beli_gratis' ? mt_rand(1, 3) * 1000 : (mt_rand(0, 2) ? 0 : 3000),
            'free_qty_m' => 1000, 'product_ids' => mt_rand(0, 1) ? null : ['p'.mt_rand(1, 5), 'p9'], 'category_ids' => mt_rand(0, 1) ? null : ['k'.mt_rand(1, 3)], 'outlet_ids' => mt_rand(0, 4) ? null : ['o2'], 'tier_ids' => mt_rand(0, 4) ? null : ['t1'], 'channels' => mt_rand(0, 4) ? null : ['dinein'],
            'members_only' => mt_rand(0, 5) === 0, 'birthday_only' => mt_rand(0, 6) === 0, 'starts_on' => mt_rand(0, 4) ? null : '2026-12-10', 'ends_on' => mt_rand(0, 4) ? null : '2026-12-20', 'days' => mt_rand(0, 3) ? null : [0, 6, mt_rand(1, 5)],
            'time_from' => mt_rand(0, 3) ? null : '14:00', 'time_to' => mt_rand(0, 1) ? '16:00' : '02:00', 'active' => mt_rand(0, 8) > 0];
    }
    $c = ['outlet_id' => 'o'.mt_rand(1, 2), 'channel' => mt_rand(0, 1) ? 'dinein' : 'toko', 'customer' => mt_rand(0, 1) ? null : ['tier_id' => mt_rand(0, 1) ? 't1' : null, 'birthday' => mt_rand(0, 1) ? '1994-12-24' : null], 'date' => ['2026-12-24', '2026-12-05', '2026-12-15'][mt_rand(0, 2)], 'time' => ['09:00', '14:00', '15:59', '16:00', '23:30', '01:00'][mt_rand(0, 5)], 'dow' => mt_rand(0, 6)];
    $prod = ['price' => 5000, 'prices' => [['min_qty_m' => 10000, 'price' => 4500], ['level_id' => 'L1', 'price' => 4000], ['outlet_id' => 'o2', 'price' => 5200], ['outlet_id' => 'o2', 'level_id' => 'L1', 'min_qty_m' => 5000, 'price' => 3900]]];
    $q = mt_rand(1, 15) * 1000;
    $lv = mt_rand(0, 1) ? 'L1' : null;
    $u = mt_rand(0, 3) ? null : ['name' => 'dus', 'factor_m' => 12000, 'price' => mt_rand(0, 1) ? 0 : 50000];
    $out['promo'][] = ['lines' => $lines, 'promos' => $pr, 'ctx' => $c, 'out' => (object) Promos::apply($lines, $pr, $c), 'harga' => ['p' => $prod, 'outlet' => $c['outlet_id'], 'level' => $lv, 'qty_m' => $q, 'unit' => $u, 'out' => Promos::price($prod, $c['outlet_id'], $lv, $q, $u)]];
}
file_put_contents(__DIR__.'/../shared/uji-hitung.json', json_encode($out, JSON_UNESCAPED_UNICODE));
echo count($out['hitung']), ' + ', count($out['promo']), "\n";
