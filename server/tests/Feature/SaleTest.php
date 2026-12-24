<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerPackage;
use App\Models\GiftCard;
use App\Models\Order;
use App\Models\Refund;
use App\Models\Shift;
use App\Models\Voucher;
use App\Services\Reports;
use App\Support\Settings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class SaleTest extends TestCase
{
    public function test_penjualan_mengurangi_stok_dan_membuat_jurnal(): void
    {
        $this->boot();
        $p = $this->product(['price' => 12000], 10, 7000);
        $this->openShift();
        $r = $this->ok($this->op('sale.create', $this->sale([[$p, 3]])));
        $this->assertSame('selesai', $r['status']);
        $this->assertSame(36000, $r['total']);
        $this->assertArrayNotHasKey('cogs', $r, 'modal tidak boleh sampai ke kasir');
        $this->assertSame(7000, $this->qty($p));
        $this->assertSame(36000, $this->balance('1101'));
        $this->assertSame(21000, $this->balance('5101'));
        $this->assertBooks();
    }

    public function test_kiriman_ulang_tidak_membuat_transaksi_ganda(): void
    {
        $this->boot();
        $p = $this->product([], 10, 5000);
        $op = $this->op('sale.create', $d = $this->sale([[$p, 1]]));
        $a = $this->push($op, $op);
        $b = $this->push($op);
        $this->assertSame(['ok', 'ok', 'ok'], [$a[0]['status'], $a[1]['status'], $b[0]['status']]);
        // Operasi baru dengan nomor transaksi yang sama (misalnya aplikasi dipasang ulang) juga aman.
        $this->ok($this->op('sale.create', $d));
        $this->assertSame(1, Order::count());
        $this->assertSame(9000, $this->qty($p));
        $this->assertSame(1, DB::table('payments')->count());
        $this->assertBooks();
    }

    public function test_total_yang_salah_ditolak_dan_tidak_mengubah_apa_pun(): void
    {
        $this->boot();
        $p = $this->product([], 10, 5000);
        $this->rejected($this->op('sale.create', $this->sale([[$p, 2]], ['totals' => ['total' => 15000, 'rounding' => 0], 'payments' => [['id' => (string) Str::uuid7(), 'method' => 'tunai', 'amount' => 15000]]])), 'berbeda');
        $this->rejected($this->op('sale.create', $this->sale([[$p, 2]], ['payments' => [['id' => (string) Str::uuid7(), 'method' => 'tunai', 'amount' => 5000]]])), 'tidak sama dengan total');
        $this->assertSame(10000, $this->qty($p));
        $this->assertSame(0, Order::count());
        $this->assertBooks();
    }

    public function test_tanda_tangan_palsu_dan_hak_ditolak(): void
    {
        $this->boot();
        $p = $this->product([], 5, 1000);
        $op = $this->op('sale.create', $this->sale([[$p, 1]]));
        $op['payload'] = str_replace('"qty_m":1000', '"qty_m":2000', $op['payload']);
        $this->rejected($op, 'Tanda tangan');
        $op = $this->op('sale.create', $this->sale([[$p, 1]]));
        $op['user_id'] = $this->owner->id; // mengaku sebagai pemilik
        $this->rejected($op, 'Tanda tangan');
        $this->rejected($this->op('sale.create', $this->sale([[$p, 1]]), $this->staff('Koki', 'Dapur')), 'tidak punya hak');
        $this->assertSame(5000, $this->qty($p));
    }

    public function test_pajak_service_pembulatan_dan_laporan_sama_dengan_buku_besar(): void
    {
        $this->boot();
        $p = $this->product(['price' => 23450], 50, 9000);
        $cfg = ['tax_bp' => 1000, 'service_bp' => 500, 'service_base' => 'after', 'round_to' => 100, 'round_mode' => 'nearest'];
        $this->ok($this->op('sale.create', $this->sale([[$p, 3]], ['cfg' => $cfg, 'discount' => ['type' => 'pct', 'value' => 1000]])));
        $this->ok($this->op('sale.create', $this->sale([[$p, 2]], ['cfg' => ['tax_bp' => 1100, 'tax_inclusive' => true]], 'qris')));
        $t = Settings::today();
        $f = ['from' => $t, 'to' => $t, 'outlets' => [$this->outlet->id]];
        $r = Reports::ringkasan($f);
        $pl = Reports::laba_rugi($f);
        $rows = collect($pl['rows'])->pluck('amount', 'code');
        $this->assertSame($r['net_sales'], $rows['4101'] + ($rows['4104'] ?? 0));
        $this->assertSame($r['net_cogs'], $pl['cogs']);
        $this->assertSame($r['net_tax'], -$this->balance('2102'));
        $this->assertTrue(Reports::neraca($f)['balanced']);
        $this->assertBooks();
    }

    public function test_void_perlu_atasan_dan_mengembalikan_semuanya(): void
    {
        $this->boot();
        $p = $this->product([], 10, 4000);
        $this->openShift();
        $o = $this->ok($this->op('sale.create', $this->sale([[$p, 4]])));
        $this->rejected($this->op('sale.void', ['order_id' => $o['id'], 'reason' => 'salah']), 'persetujuan');
        $this->rejected($this->op('sale.void', ['order_id' => $o['id'], 'reason' => 'salah', 'approvals' => [$this->approve($this->cashier, 'void', $o['id'])]]), 'persetujuan');
        $this->rejected($this->op('sale.void', ['order_id' => $o['id'], 'reason' => 'salah', 'approvals' => [$this->approve($this->manager, 'void', (string) Str::uuid7())]]), 'persetujuan');
        $this->rejected($this->op('sale.void', ['order_id' => $o['id'], 'reason' => '', 'approvals' => [$this->approve($this->manager, 'void', $o['id'])]]), 'Alasan');
        $this->ok($this->op('sale.void', ['order_id' => $o['id'], 'reason' => 'salah pesan', 'approvals' => [$this->approve($this->manager, 'void', $o['id'])]]));
        $this->assertSame(10000, $this->qty($p));
        foreach (['1101', '4101', '5101'] as $a) {
            $this->assertSame(0, $this->balance($a));
        }
        $log = DB::table('audit_logs')->where('action', 'void')->first();
        $this->assertSame($this->cashier->id, $log->user_id);
        $this->assertSame($this->manager->id, $log->approver_id);
        $this->assertBooks();
    }

    public function test_refund_sebagian_lalu_sisanya_pas_sampai_rupiah_terakhir(): void
    {
        $this->boot();
        $p = $this->product(['price' => 3333], 10, 1111);
        $this->openShift();
        $o = $this->ok($this->op('sale.create', $this->sale([[$p, 3]], ['cfg' => ['tax_bp' => 1100], 'discount' => ['type' => 'amt', 'value' => 100]])));
        $line = $o['items'][0]['id'];
        $left = $o['total'];
        for ($i = 0, $done = 0; $i < 3; $i++, $done += 1000) {
            $amt = \App\Services\Cart::refundPart($o['items'][0]['total'], 3000, $done, 1000);
            $id = (string) Str::uuid7();
            $d = ['id' => $id, 'order_id' => $o['id'], 'shift_id' => $this->shiftId, 'reason' => 'rusak', 'lines' => [['line_id' => $line, 'qty_m' => 1000, 'restock' => true]], 'payouts' => [['method' => 'tunai', 'amount' => $amt]], 'approvals' => [$this->approve($this->manager, 'refund', $id)]];
            $this->ok($op = $this->op('sale.refund', $d));
            $this->push($op); // ulang
            $left -= $amt;
        }
        $this->assertSame(0, $left);
        $this->assertSame(3, Refund::count());
        $this->assertSame(10000, $this->qty($p));
        $this->assertSame(0, $this->balance('1101'));
        $this->assertSame(0, $this->balance('2102'));
        $this->assertSame(0, $this->balance('5101'));
        $id = (string) Str::uuid7();
        $this->rejected($this->op('sale.refund', ['id' => $id, 'order_id' => $o['id'], 'reason' => 'lagi', 'lines' => [['line_id' => $line, 'qty_m' => 1000]], 'payouts' => [['method' => 'tunai', 'amount' => 1]], 'approvals' => [$this->approve($this->manager, 'refund', $id)]]), 'melebihi');
        $this->assertBooks();
    }

    public function test_tukar_barang(): void
    {
        $this->boot();
        $a = $this->product(['price' => 50000], 5, 30000);
        $b = $this->product(['price' => 65000], 5, 40000);
        $o = $this->ok($this->op('sale.create', $this->sale([[$a, 1]])));
        $rid = (string) Str::uuid7();
        $this->ok($this->op('sale.refund', ['id' => $rid, 'order_id' => $o['id'], 'reason' => 'tukar ukuran', 'lines' => [['line_id' => $o['items'][0]['id'], 'qty_m' => 1000]], 'payouts' => [['method' => 'tukar', 'amount' => 50000]]], $this->manager));
        $pay = fn ($x, $y) => ['payments' => [['id' => (string) Str::uuid7(), 'method' => 'tukar', 'amount' => $x, 'ref' => $rid], ['id' => (string) Str::uuid7(), 'method' => 'tunai', 'amount' => $y]]];
        $this->ok($this->op('sale.create', $this->sale([[$b, 1]], $pay(50000, 15000))));
        $this->rejected($this->op('sale.create', $this->sale([[$b, 1]], $pay(50000, 15000))), 'tukar');
        $this->assertSame(65000, $this->balance('1101'));
        $this->assertSame(0, $this->balance('2104'));
        $this->assertBooks();
    }

    public function test_diskon_besar_tanpa_izin_ditandai_bukan_dibuang(): void
    {
        $this->boot();
        $p = $this->product([], 5, 1000);
        $o = $this->ok($this->op('sale.create', $this->sale([[$p, 1]], ['discount' => ['type' => 'pct', 'value' => 5000]])));
        $this->assertSame('diskon', $o['flags'][0]['code']);
        $id = (string) Str::uuid7();
        $o = $this->ok($this->op('sale.create', $this->sale([[$p, 1]], ['id' => $id, 'discount' => ['type' => 'pct', 'value' => 5000], 'approvals' => [$this->approve($this->manager, 'diskon', $id, '5000')]])));
        $this->assertNull($o['flags']);
        $o = $this->ok($this->op('sale.create', $this->sale([[$p, 1, ['price' => 100]]])));
        $this->assertSame('harga', $o['flags'][0]['code']);
    }

    public function test_tutup_shift_menghitung_kas_seharusnya(): void
    {
        $this->boot();
        $p = $this->product(['price' => 20000], 20, 8000);
        $s = $this->openShift(100000);
        $o = $this->ok($this->op('sale.create', $this->sale([[$p, 2]])));
        $this->ok($this->op('sale.create', $this->sale([[$p, 1]], [], 'qris')));
        $this->rejected($this->op('cash.move', ['id' => (string) Str::uuid7(), 'shift_id' => $s, 'type' => 'keluar', 'amount' => 5000, 'reason' => 'x']), 'hak');
        $this->ok($this->op('cash.move', ['id' => (string) Str::uuid7(), 'shift_id' => $s, 'type' => 'keluar', 'amount' => 15000, 'reason' => 'beli es', 'account_id' => \App\Services\Books::id('5207')], $this->manager));
        $id = (string) Str::uuid7();
        $this->ok($this->op('sale.refund', ['id' => $id, 'order_id' => $o['id'], 'shift_id' => $s, 'reason' => 'x', 'lines' => [['line_id' => $o['items'][0]['id'], 'qty_m' => 1000]], 'payouts' => [['method' => 'tunai', 'amount' => 20000]]], $this->manager));
        $r = $this->ok($this->op('shift.close', ['shift_id' => $s, 'counted_cash' => 104000]));
        $this->assertSame(100000 + 40000 - 15000 - 20000, $r['expected_cash']);
        $this->assertSame(-1000, $r['difference']);
        $this->assertSame(1000, $this->balance('5204'));
        $this->rejected($this->op('sale.void', ['order_id' => $o['id'], 'reason' => 'x'], $this->manager));
        $this->assertBooks();
    }

    public function test_tempo_piutang_dan_cicilan(): void
    {
        $this->boot();
        $p = $this->product(['price' => 100000], 5, 60000);
        $c = Customer::create(['name' => 'Budi', 'credit_limit' => 150000]);
        $this->rejected($this->op('sale.create', $this->sale([[$p, 1]], [], 'tempo')), 'pelanggan');
        $this->ok($this->op('sale.create', $this->sale([[$p, 1]], ['customer_id' => $c->id], 'tempo')));
        $o = $this->ok($this->op('sale.create', $this->sale([[$p, 1]], ['customer_id' => $c->id], 'tempo')));
        $this->assertSame(['tempo', 'piutang'], array_column($o['flags'], 'code')); // kasir tanpa hak tempo, dan lewat batas
        $s = $this->openShift(0);
        $op = $this->op('debt.pay', ['id' => (string) Str::uuid7(), 'customer_id' => $c->id, 'amount' => 80000, 'method' => 'tunai', 'shift_id' => $s]);
        $this->ok($op);
        $this->push($op);
        $this->assertSame(120000, $c->refresh()->debt);
        $this->assertSame(120000, $this->balance('1103'));
        $this->assertSame(80000, \App\Services\ShiftService::summary(Shift::find($s))['expected_cash']);
        $this->rejected($this->op('debt.pay', ['id' => (string) Str::uuid7(), 'customer_id' => $c->id, 'amount' => 500000, 'method' => 'transfer']), 'melebihi');
        $this->assertBooks();
    }

    public function test_voucher_kartu_hadiah_dan_poin_hanya_sekali_pakai(): void
    {
        $this->boot();
        $p = $this->product(['price' => 50000], 20, 20000);
        Voucher::create(['code' => 'HEMAT', 'name' => 'x', 'type' => 'persen', 'value' => 1000, 'quota' => 1]);
        $v = ['voucher_code' => 'hemat', 'voucher_amount' => 5000];
        $this->ok($this->op('sale.create', $this->sale([[$p, 1]], $v)));
        $this->rejected($this->op('sale.create', $this->sale([[$p, 1]], $v)), 'Kuota');
        $this->rejected($this->op('sale.create', $this->sale([[$p, 1]], ['voucher_amount' => 5000])), 'voucher');

        GiftCard::create(['code' => 'KH1', 'initial' => 60000, 'balance' => 60000]);
        $gc = fn () => ['payments' => [['id' => (string) Str::uuid7(), 'method' => 'kartu_hadiah', 'amount' => 50000, 'ref' => 'kh1']]];
        $this->ok($this->op('sale.create', $this->sale([[$p, 1]], $gc())));
        $this->rejected($this->op('sale.create', $this->sale([[$p, 1]], $gc())), 'tinggal');
        $this->assertSame(10000, GiftCard::first()->balance);

        $c = Customer::create(['name' => 'Citra']);
        $this->ok($this->op('sale.create', $this->sale([[$p, 1]], ['customer_id' => $c->id])));
        $this->assertSame(5, $c->refresh()->points);
        $this->rejected($this->op('sale.create', $this->sale([[$p, 1]], ['customer_id' => $c->id, 'points_used' => 9])), 'Poin tidak cukup');
        $o = $this->ok($this->op('sale.create', $this->sale([[$p, 1]], ['customer_id' => $c->id, 'points_used' => 5])));
        $this->assertSame(49500, $o['total']);
        $this->assertSame(4, $c->refresh()->points);
        $this->ok($this->op('sale.void', ['order_id' => $o['id'], 'reason' => 'x'], $this->manager));
        $this->assertSame(5, $c->refresh()->points);
        $this->assertBooks();
    }

    public function test_resep_topping_dan_paket(): void
    {
        $this->boot();
        $kopi = $this->product(['name' => 'Biji', 'type' => 'bahan', 'unit' => 'g'], 1000, 200);
        $susu = $this->product(['name' => 'Susu', 'type' => 'bahan', 'unit' => 'ml'], 5000, 20);
        $latte = $this->product(['name' => 'Latte', 'price' => 25000, 'track_stock' => false, 'components' => [['product_id' => $kopi->id, 'qty_m' => 18000], ['product_id' => $susu->id, 'qty_m' => 150000]]]);
        $paket = $this->product(['name' => 'Paket dua', 'price' => 45000, 'track_stock' => false, 'components' => [['product_id' => $latte->id, 'qty_m' => 2000]]]);
        $extra = ['modifiers' => [['id' => 'x', 'name' => 'Ekstra', 'price' => 5000, 'qty' => 1, 'product_id' => $kopi->id, 'qty_m' => 9000]]];
        $o = $this->ok($this->op('sale.create', $this->sale([[$latte, 1, $extra], [$paket, 1]])));
        $this->assertSame(1000000 - 18000 - 9000 - 36000, $this->qty($kopi));
        $this->assertSame(5000000 - 450000, $this->qty($susu));
        $this->assertSame((18 + 9 + 36) * 200 + 450 * 20, $this->balance('5101'));
        $id = (string) Str::uuid7();
        $l = collect($o['items'])->firstWhere('name', 'Paket dua');
        $this->ok($this->op('sale.refund', ['id' => $id, 'order_id' => $o['id'], 'reason' => 'tumpah', 'lines' => [['line_id' => $l['id'], 'qty_m' => 1000, 'restock' => false]], 'payouts' => [['method' => 'tunai', 'amount' => 45000]]], $this->manager));
        $this->assertSame(937000, $this->qty($kopi), 'makanan yang sudah dibuat tidak kembali jadi bahan');
        $this->assertBooks();
    }

    public function test_paket_prabayar(): void
    {
        $this->boot();
        $jasa = $this->product(['name' => 'Creambath', 'type' => 'jasa', 'track_stock' => false, 'price' => 60000]);
        $pk = $this->product(['name' => 'Paket 5x', 'type' => 'jasa', 'track_stock' => false, 'price' => 250000, 'package_uses' => 2]);
        $c = Customer::create(['name' => 'Fitri']);
        $this->rejected($this->op('sale.create', $this->sale([[$pk, 1]])), 'pelanggan');
        $this->ok($this->op('sale.create', $this->sale([[$pk, 1]], ['customer_id' => $c->id])));
        $k = CustomerPackage::first();
        $use = fn () => $this->sale([[$jasa, 1, ['discount' => ['type' => 'pct', 'value' => 10000], 'meta' => ['package_id' => $k->id]]]], ['customer_id' => $c->id]);
        $this->ok($this->op('sale.create', $use()));
        $this->ok($this->op('sale.create', $use()));
        $this->rejected($this->op('sale.create', $use()), 'habis');
        $this->assertSame(2, $k->refresh()->used);
    }

    public function test_nomor_seri_tidak_bisa_dijual_dua_kali(): void
    {
        $this->boot();
        $p = $this->product(['name' => 'HP', 'price' => 2000000, 'track_serial' => true], 3, 1500000);
        $m = ['meta' => ['serials' => ['IMEI1']]];
        $this->ok($this->op('sale.create', $this->sale([[$p, 1, $m]])));
        $this->rejected($this->op('sale.create', $this->sale([[$p, 1, $m]])), 'sudah terjual');
        $this->assertSame(2000, $this->qty($p));
    }
}
