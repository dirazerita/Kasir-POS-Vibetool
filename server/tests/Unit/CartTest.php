<?php

namespace Tests\Unit;

use App\Services\Cart;
use App\Services\Promos;
use PHPUnit\Framework\TestCase;

class CartTest extends TestCase
{
    public function test_contoh_tulisan_tangan(): void
    {
        foreach (json_decode(file_get_contents(__DIR__.'/../../../shared/uji-hitung-tetap.json'), true) as $c) {
            $r = Cart::calc($c['in']);
            foreach ($c['harap'] as $k => $v) {
                $this->assertSame($v, $r[$k], "{$c['nama']}: $k");
            }
        }
    }

    public function test_contoh_bersama_dan_jumlah_baris_selalu_pas(): void
    {
        $d = json_decode(file_get_contents(__DIR__.'/../../../shared/uji-hitung.json'), true);
        foreach ($d['hitung'] as $i => $c) {
            $r = Cart::calc($c['in']);
            $this->assertSame($c['out'], $r, "contoh $i");
            foreach (['gross', 'item_discount', 'order_discount', 'net', 'service', 'tax'] as $k) {
                $this->assertSame($r[$k], array_sum(array_column($r['lines'], $k)));
            }
            $this->assertSame($r['total'], array_sum(array_column($r['lines'], 'total')) + $r['delivery_fee'] + $r['tip'] + $r['rounding']);
        }
        foreach ($d['promo'] as $i => $c) {
            $this->assertEquals($c['out'], Promos::apply($c['lines'], $c['promos'], $c['ctx']), "promo $i");
        }
    }

    public function test_retur_bertahap_jumlahnya_sama_dengan_total(): void
    {
        for ($i = 0; $i < 300; $i++) {
            $total = random_int(1, 999999);
            $qty = random_int(1, 20) * 1000;
            $done = $sum = 0;
            while ($done < $qty) {
                $q = min($qty - $done, random_int(1, 5000));
                $sum += Cart::refundPart($total, $qty, $done, $q);
                $done += $q;
            }
            $this->assertSame($total, $sum);
        }
    }
}
