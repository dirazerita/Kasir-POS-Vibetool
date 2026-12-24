<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Supplier;
use App\Services\Reports;
use App\Services\StaffService;
use App\Support\Ctx;
use App\Support\Settings;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Alur di luar meja kasir: sambungan API, karyawan, titipan, waralaba, bank, dan data pelanggan. */
class LengkapTest extends TestCase
{
    private function today(): array
    {
        return ['from' => Settings::today(), 'to' => Settings::today(), 'outlets' => [$this->outlet->id]];
    }

    public function test_api_terbuka_dan_izin_kuncinya(): void
    {
        $this->boot();
        $p = $this->product(['price' => 12000, 'sku' => 'A1'], 5, 7000);
        $t = $this->userToken($this->owner);
        $baca = $this->withToken($t)->postJson('/api/api-keys', ['name' => 'Laporan'])->assertOk()->json('key');
        $tulis = $this->withToken($t)->postJson('/api/api-keys', ['name' => 'Toko', 'write' => true])->assertOk()->json('key');
        $this->withToken($t)->getJson('/api/v1/products')->assertStatus(401);
        $this->withToken($baca)->getJson('/api/v1/products?sku=A1')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.price', 12000)->assertJsonMissingPath('data.0.cost');
        $this->withToken($baca)->getJson('/api/v1/stock')->assertOk()->assertJsonPath('data.0.qty_m', 5000);
        $body = ['outlet_id' => $this->outlet->id, 'name' => 'Web', 'phone' => '0812345678', 'items' => [['product_id' => $p->id, 'qty' => 2, 'price' => 1]]];
        $this->withToken($baca)->postJson('/api/v1/orders', $body)->assertStatus(403);
        $this->withToken($tulis)->postJson('/api/v1/orders', $body)->assertStatus(201)->assertJsonPath('total', 24000);
        $this->withToken($tulis)->getJson('/api/v1/orders?status=buka')->assertOk()->assertJsonPath('total', 1);
        $this->withToken($baca)->getJson('/api/me')->assertStatus(401);
    }

    public function test_satuan_besar_dan_kartu_stok(): void
    {
        $this->boot();
        $this->openShift();
        $p = $this->product(['price' => 3000], 100, 2000);
        $this->ok($this->op('sale.create', $this->sale([[$p, 2, ['unit' => 'dus', 'factor_m' => 24000, 'price' => 65000]], [$p, 1]])));
        $this->assertSame(51000, $this->qty($p));
        $r = $this->as($this->owner)->getJson("/api/stock-movements?product_id={$p->id}")->assertOk()->json();
        $this->assertSame(51000, array_sum(array_column($r, 'qty_m')));
        $this->assertBooks();
    }

    public function test_komisi_absensi_dan_gaji(): void
    {
        $this->boot();
        $this->openShift();
        $usaha = Ctx::business();
        $this->cashier->update(['commission_bp' => 500, 'pay_type' => 'harian', 'base_pay' => 100000, 'allowance' => 20000]);
        $a = $this->product(['price' => 50000], 10, 1000);
        $b = $this->product(['price' => 80000, 'type' => 'jasa', 'track_stock' => false, 'commission_amount' => 15000]);
        $this->ok($this->op('sale.create', $this->sale([[$a, 2], [$b, 1, ['staff_id' => $this->cashier->id]]])));
        $this->assertSame(5000 + 15000, StaffService::commissions(...array_slice(array_values($this->today()), 0, 2))[0]['commission']);
        $this->ok($this->op('attendance', ['type' => 'masuk', 'at' => now()->subMinutes(2)->toIso8601ZuluString()]));
        $this->ok($this->op('attendance', ['type' => 'pulang']));
        $gaji = collect($this->as($this->owner)->postJson('/api/payroll', ['period' => substr(Settings::today(), 0, 7)])->assertOk()->json())->firstWhere('user_id', $this->cashier->id);
        $this->assertSame(100000 + 20000 + 20000, $gaji['total']);
        $this->as($this->owner)->postJson("/api/payroll/{$gaji['id']}/pay", ['method' => 'transfer'])->assertOk();
        Ctx::set($usaha);
        $this->assertSame(140000, $this->balance('5201'));
        $this->assertBooks();
    }

    public function test_titipan_dan_royalti_waralaba(): void
    {
        $this->boot();
        $this->openShift();
        $usaha = Ctx::business();
        $s = Supplier::create(['name' => 'Penitip']);
        $p = $this->product(['price' => 10000, 'cost' => 7000, 'consignor_id' => $s->id, 'track_stock' => false]);
        $this->outlet->update(['is_franchise' => true, 'royalty_bp' => 500]);
        $this->ok($this->op('sale.create', $this->sale([[$p, 3]])));
        $k = array_values(Reports::konsinyasi($this->today()))[0];
        $this->assertSame([30000, 21000], [$k['net'], $k['owed']]);
        $this->as($this->owner)->postJson('/api/consignors/pay', ['supplier_id' => $s->id, 'amount' => 15000, 'method' => 'transfer'])->assertOk();
        Ctx::set($usaha);
        $this->assertSame(6000, array_values(Reports::konsinyasi($this->today()))[0]['left']);
        $this->assertSame(1500, Reports::waralaba($this->today())[0]['royalty']);
        $this->assertBooks();
    }

    public function test_cocokkan_mutasi_bank(): void
    {
        $this->boot();
        $this->openShift();
        $p = $this->product(['price' => 45000], 10, 1000);
        $this->ok($this->op('sale.create', $this->sale([[$p, 1]], [], 'transfer')));
        $rows = [['date' => Settings::today(), 'amount' => 45000, 'description' => 'TRF'], ['date' => Settings::today(), 'amount' => -2500, 'description' => 'ADM']];
        $this->as($this->owner)->postJson('/api/bank/import', ['rows' => $rows])->assertOk()->assertJson(['imported' => 2, 'matched' => 1]);
        $this->as($this->owner)->postJson('/api/bank/import', ['rows' => $rows])->assertOk()->assertJson(['imported' => 0, 'matched' => 0]);
    }

    public function test_gabung_dan_hapus_data_pelanggan(): void
    {
        $this->boot();
        $this->openShift();
        $a = Customer::create(['name' => 'Budi', 'phone' => '62811', 'points' => 10]);
        $b = Customer::create(['name' => 'Budi S', 'points' => 5, 'email' => 'budi@uji.test']);
        $p = $this->product(['price' => 20000], 10, 1000);
        $this->ok($this->op('sale.create', $this->sale([[$p, 1]], ['customer_id' => $b->id, 'guest_name' => 'Budi S'])));
        $this->as($this->owner)->postJson("/api/customers/{$a->id}/merge", ['other_id' => $b->id])->assertOk();
        $a->refresh(); // 10 + 5 + 2 poin dari belanja 20.000
        $this->assertSame([17, 20000, 'budi@uji.test'], [$a->points, $a->total_spend, $a->email]);
        $this->as($this->owner)->postJson("/api/customers/{$a->id}/forget")->assertOk();
        $this->assertSame(0, DB::table('customers')->where('name', 'like', 'Budi%')->whereNull('deleted_at')->count());
        $this->assertNull(DB::table('orders')->value('guest_name'));
        $this->assertNull(DB::table('customers')->where('id', $a->id)->value('email'));
    }

    public function test_uang_asing_dicatat_dalam_rupiah(): void
    {
        $this->boot(['currencies' => [['code' => 'USD', 'rate' => 16000]]]);
        $this->openShift();
        $p = $this->product(['price' => 150000], 5, 1000);
        $d = $this->sale([[$p, 1]]);
        $d['payments'][0] += ['currency' => 'USD', 'fx_amount_c' => 1000, 'fx_rate' => 16000, 'tendered' => 160000, 'change' => 10000];
        $this->ok($this->op('sale.create', $d));
        $y = DB::table('payments')->first();
        $this->assertSame(['USD', 1000, 150000, 10000], [$y->currency, (int) $y->fx_amount_c, (int) $y->amount, (int) $y->change]);
        $this->assertBooks();
    }
}
