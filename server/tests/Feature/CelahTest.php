<?php

namespace Tests\Feature;

use App\Http\Controllers\AuthController;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\Payment;
use App\Models\PaymentIntent;
use App\Models\Promo;
use App\Models\Role;
use App\Models\Shift;
use App\Services\Payments\Intents;
use App\Support\Ctx;
use App\Support\Settings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Kejadian langka yang bisa menghilangkan uang, stok, atau hak akses. Tiap uji pernah gagal sebelum diperbaiki. */
class CelahTest extends TestCase
{
    private function buka(array $items, array $o = []): array
    {
        $d = $this->sale($items, $o);
        unset($d['payments'], $d['totals']);
        $this->ok($this->op('order.put', $d));

        return $d;
    }

    private function audit(string $action): int
    {
        return DB::table('audit_logs')->where('action', $action)->count();
    }

    public function test_bayar_ulang_dengan_cara_lain_ditolak(): void
    {
        $this->boot();
        $this->openShift();
        $d = $this->sale([[$this->product([], 10, 1000), 1]]);
        $this->ok($this->op('sale.create', $d));
        $this->ok($this->op('sale.create', $d));
        $d['payments'] = [['id' => (string) Str::uuid7(), 'method' => 'tunai', 'amount' => 10000]];
        $this->rejected($this->op('sale.create', $d), 'sudah lunas');
        $this->assertSame(1, Payment::count());
    }

    public function test_uang_qris_yang_masuk_setelah_tagihan_berubah_tetap_tercatat(): void
    {
        $this->boot();
        $this->openShift();
        $p = $this->product([], 10, 1000);
        $d = $this->buka([[$p, 1]]);
        Order::whereKey($d['id'])->update(['meta' => json_encode(['publik' => true])]);
        $i = fn ($amt) => PaymentIntent::create(['outlet_id' => $this->outlet->id, 'order_id' => $d['id'], 'provider' => 'midtrans', 'kind' => 'qris', 'amount' => $amt, 'external_id' => Str::random(10), 'status' => 'menunggu']);
        $this->assertSame('lunas', Intents::settle($a = $i(15000), 'lunas')->status);
        Intents::orphan($a, Order::find($d['id']));
        $this->assertSame([0, 1], [Payment::count(), $this->audit('bayar_lebih')]);
        // Nilai yang pas dicatat sendiri, lalu kasir yang menunggu di layar tetap bisa menutup transaksinya.
        $b = $i(10000);
        Intents::settle($b, 'lunas');
        $this->assertSame(1, Payment::count());
        $s = $d + ['totals' => ['total' => 10000, 'rounding' => 0], 'payments' => [['id' => (string) Str::uuid7(), 'method' => 'qris_dinamis', 'amount' => 10000, 'intent_id' => $b->id]]];
        $this->ok($this->op('sale.create', $s));
        $this->assertSame(['selesai', 1], [Order::find($d['id'])->status, Payment::count()]);
        Intents::settle($i(10000), 'lunas');
        $this->assertSame(2, $this->audit('bayar_lebih'));
    }

    public function test_uang_masuk_yang_tidak_terpakai_dilaporkan_sekali(): void
    {
        $this->boot();
        $d = $this->buka([[$this->product([], 5, 1000), 1]]);
        PaymentIntent::create(['outlet_id' => $this->outlet->id, 'order_id' => $d['id'], 'provider' => 'midtrans', 'kind' => 'qris', 'amount' => 10000, 'external_id' => 'X1', 'status' => 'lunas', 'paid_at' => now()->subHour()]);
        $this->artisan('pos:cek-bayar')->assertOk();
        $this->artisan('pos:cek-bayar')->assertOk();
        $this->assertSame(1, $this->audit('bayar_lebih'));
    }

    public function test_batal_pesanan_beruang_muka_harus_menyebut_pengembalian(): void
    {
        $this->boot();
        $this->openShift();
        $d = $this->buka([[$this->product([], 5, 1000), 1]]);
        $this->ok($this->op('order.deposit', ['order_id' => $d['id'], 'payment' => ['id' => (string) Str::uuid7(), 'method' => 'tunai', 'amount' => 4000]]));
        $this->rejected($this->op('order.cancel', ['order_id' => $d['id'], 'reason' => 'x'], $this->manager), 'uang muka');
        $this->ok($this->op('order.cancel', ['order_id' => $d['id'], 'reason' => 'x', 'refund_amount' => 4000], $this->manager));
        $this->assertSame(0, $this->balance('2103'));
    }

    public function test_pengatur_terbatas_tidak_bisa_memperluas_haknya(): void
    {
        $this->boot();
        $b = Outlet::create(['name' => 'B', 'code' => 'B']);
        $this->manager->update(['outlet_ids' => [$this->outlet->id]]);
        $kasirB = $this->staff('Kasir B', 'Kasir');
        $kasirB->update(['outlet_ids' => [$b->id]]);
        $this->cashier->update(['outlet_ids' => [$this->outlet->id]]);
        $r = Role::create(['name' => 'Admin', 'permissions' => ['pengaturan', 'laporan']]);
        $admin = $this->staff('Admin', 'Admin');
        $tinggi = Role::where('name', 'Akuntan')->value('id');
        $t = $this->userToken($this->manager);
        $u = fn ($x) => "/api/r/users/{$x->id}";
        $this->withToken($t)->putJson($u($this->manager), ['outlet_ids' => []])->assertStatus(403);
        $this->withToken($t)->putJson($u($this->manager), ['outlet_ids' => [$this->outlet->id, $b->id]])->assertStatus(403);
        $this->withToken($t)->putJson($u($kasirB), ['name' => 'X'])->assertStatus(403);
        $this->withToken($t)->putJson($u($this->cashier), ['name' => 'Baru'])->assertOk();
        $this->withToken($t)->deleteJson($u($kasirB))->assertStatus(422);
        $ta = $this->userToken($admin);
        $this->withToken($ta)->putJson("/api/r/roles/{$r->id}", ['permissions' => ['pengaturan', 'laporan', 'keuangan']])->assertStatus(403);
        $this->withToken($ta)->putJson("/api/r/roles/$tinggi", ['permissions' => ['laporan']])->assertStatus(403);
        $this->withToken($ta)->putJson("/api/r/roles/{$r->id}", ['permissions' => ['pengaturan']])->assertOk();
    }

    public function test_gangguan_server_tidak_mengacak_urutan(): void
    {
        $this->boot();
        $this->openShift();
        $sale = $this->op('sale.create', $this->sale([[$this->product([], 5, 1000), 1]]));
        $tutup = $this->op('shift.close', ['shift_id' => $this->shiftId, 'counted_cash' => 110000]);
        $n = 0;
        DB::listen(function ($q) use (&$n) {
            if (str_contains($q->sql, 'insert into') && str_contains($q->sql, 'order_items') && $n++ === 0) {
                throw new \RuntimeException('gangguan sesaat');
            }
        });
        $this->assertSame(['coba_lagi', 'coba_lagi'], array_column($this->push($sale, $tutup), 'status'));
        $this->assertNull(Shift::find($this->shiftId)->closed_at);
        $this->assertSame(['ok', 'ok'], array_column($this->push($sale, $tutup), 'status'));
        $this->assertSame(0, (int) Shift::find($this->shiftId)->difference);
    }

    public function test_catatan_yang_selalu_gagal_akhirnya_ditandai(): void
    {
        $this->boot();
        DB::listen(function ($q) {
            if (str_contains($q->sql, 'insert into') && str_contains($q->sql, 'customers')) {
                throw new \RuntimeException('rusak');
            }
        });
        $op = $this->op('customer.save', ['id' => (string) Str::uuid7(), 'name' => 'A']);
        for ($i = 0; $i < 14; $i++) {
            $this->assertSame('coba_lagi', $this->push($op)[0]['status']);
        }
        $this->assertSame('ditolak', $this->push($op)[0]['status']);
        $this->ok($this->op('shift.open', ['id' => (string) Str::uuid7(), 'outlet_id' => $this->outlet->id, 'opening_cash' => 0]));
    }

    public function test_void_offline_yang_terkirim_besoknya(): void
    {
        $this->boot();
        $this->travelTo(now()->setTimezone('Asia/Jakarta')->setTime(22, 0));
        $this->openShift();
        $d = $this->sale([[$this->product([], 5, 1000), 1]]);
        $this->ok($this->op('sale.create', $d));
        $v = ['order_id' => $d['id'], 'reason' => 'salah', 'voided_at' => now()->toIso8601ZuluString()];
        $this->travel(10)->hours();
        $this->rejected($this->op('sale.void', ['voided_at' => null] + $v, $this->manager), 'sudah ditutup');
        $this->ok($this->op('sale.void', $v, $this->manager));
        $this->assertBooks();
    }

    public function test_promo_pajak_dan_tempo_yang_tidak_wajar_ditandai(): void
    {
        $this->boot(['tax_type' => 'ppn', 'tax_bp' => 1100, 'tax_inclusive' => false, 'service_bp' => 0]);
        $this->openShift();
        $p = $this->product([], 20, 1000);
        $c = Customer::create(['name' => 'Budi', 'credit_limit' => 1000000]);
        $pr = Promo::create(['name' => '10%', 'type' => 'persen', 'value' => 1000]);
        $cfg = ['tax_name' => 'PPN', 'tax_bp' => 1100, 'tax_inclusive' => false];
        $f = fn (array $line, array $o, string $m = 'tunai', $by = null) => array_column($this->ok($this->op('sale.create', $this->sale([[$p, 1, $line]], $o, $m), $by))['flags'] ?? [], 'code');
        $this->assertSame([], $f(['promo_id' => $pr->id, 'promo_amount' => 1000], ['cfg' => $cfg]));
        $this->assertSame(['promo'], $f(['promo_id' => $pr->id, 'promo_amount' => 9000], ['cfg' => $cfg]));
        $this->assertSame(['tarif'], $f([], ['cfg' => ['tax_bp' => 0]]));
        $this->assertSame(['tempo'], $f([], ['cfg' => $cfg, 'customer_id' => $c->id], 'tempo'));
        $this->assertSame([], $f([], ['cfg' => $cfg, 'customer_id' => $c->id], 'tempo', $this->manager));
        $id = (string) Str::uuid7();
        $this->assertSame([], $f([], ['id' => $id, 'cfg' => $cfg, 'customer_id' => $c->id, 'approvals' => [$this->approve($this->manager, 'piutang', $id, '11100')]], 'tempo'));
    }

    public function test_retur_di_cabang_lain_masuk_stok_cabang_itu(): void
    {
        $this->boot();
        $this->openShift();
        $b = Outlet::create(['name' => 'B', 'code' => 'B']);
        $p = $this->product([], 5, 1000);
        $d = $this->sale([[$p, 1]]);
        $this->ok($this->op('sale.create', $d));
        $this->ok($this->op('sale.refund', ['id' => (string) Str::uuid7(), 'order_id' => $d['id'], 'outlet_id' => $b->id, 'reason' => 'rusak', 'lines' => [['line_id' => $d['lines'][0]['id'], 'qty_m' => 1000]], 'payouts' => [['method' => 'tunai', 'amount' => 10000]]], $this->manager));
        $this->assertSame([4000, 1000], [$this->qty($p), $this->qty($p, $b)]);
        $this->assertBooks();
    }

    public function test_barang_gratis_yang_diretur_menutup_void(): void
    {
        $this->boot();
        $this->openShift();
        $p = $this->product([], 5, 1000);
        $d = $this->sale([[$p, 1], [$p, 1, ['price' => 0]]]);
        $this->ok($this->op('sale.create', $d));
        $this->ok($this->op('sale.refund', ['id' => (string) Str::uuid7(), 'order_id' => $d['id'], 'reason' => 'x', 'lines' => [['line_id' => $d['lines'][1]['id'], 'qty_m' => 1000]], 'payouts' => []], $this->manager));
        $this->rejected($this->op('sale.void', ['order_id' => $d['id'], 'reason' => 'x'], $this->manager), 'diretur');
        $this->assertSame(4000, $this->qty($p));
    }
}
