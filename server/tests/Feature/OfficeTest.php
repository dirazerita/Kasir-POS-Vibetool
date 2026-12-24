<?php

namespace Tests\Feature;

use App\Http\Controllers\AuthController;
use App\Models\Business;
use App\Models\Customer;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\Role;
use App\Models\Stock;
use App\Services\InventoryDocs;
use App\Services\SyncService;
use App\Support\Ctx;
use App\Support\Pin;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class OfficeTest extends TestCase
{
    private function ctx(): void
    {
        Ctx::set(Business::find($this->owner->business_id), $this->owner);
    }

    public function test_daftar_masuk_dan_pin(): void
    {
        $r = $this->postJson('/api/auth/register', ['business' => 'Warung Uji', 'type' => 'toko', 'name' => 'Rina', 'email' => 'rina@uji.test', 'password' => 'rahasia123', 'pin' => '482915'])->assertOk()->json();
        $this->postJson('/api/auth/register', ['business' => 'X', 'type' => 'toko', 'name' => 'R', 'email' => 'b@uji.test', 'password' => 'rahasia123', 'pin' => '123456'])->assertStatus(422);
        $this->postJson('/api/auth/login', ['email' => 'RINA@uji.test', 'password' => 'salah'])->assertStatus(401);
        $t = $this->postJson('/api/auth/login', ['email' => 'RINA@uji.test', 'password' => 'rahasia123'])->assertOk()->json('token');
        $code = $this->withToken($t)->postJson('/api/devices/invite', ['outlet_id' => $r['outlets'][0]['id'], 'name' => 'Kasir depan'])->assertOk()->json('code');
        $dev = $this->postJson('/api/auth/activate', ['code' => $code])->assertOk()->json();
        $this->postJson('/api/auth/activate', ['code' => $code])->assertStatus(401);
        $pull = $this->withToken($dev['device_token'])->postJson('/api/sync/pull', [])->assertOk()->json();
        $u = $pull['data']['users'][0];
        $this->assertArrayNotHasKey('pin_key', $u);
        $key = Pin::key('482915', $u['pin_salt']);
        $this->assertSame($u['pin_check'], hash('sha256', $key));
        $at = time();
        $this->withToken($dev['device_token'])->postJson('/api/auth/pin', ['user_id' => $u['id'], 'at' => $at, 'proof' => Pin::sign($key, "masuk|{$dev['device']['id']}|$at")])->assertOk()->assertJsonPath('user.name', 'Rina');
        $this->withToken($dev['device_token'])->postJson('/api/auth/pin', ['user_id' => $u['id'], 'at' => $at, 'proof' => Pin::sign('salah', "masuk|{$dev['device']['id']}|$at")])->assertStatus(401);
        $this->withToken($t)->deleteJson('/api/devices/'.$dev['device']['id'])->assertOk();
        $this->withToken($dev['device_token'])->postJson('/api/sync/pull', [])->assertStatus(401);
    }

    public function test_usaha_lain_tidak_bisa_melihat_atau_mengubah(): void
    {
        $this->boot();
        $a = $this->product(['name' => 'Rahasia A'], 5, 1000);
        $c = Customer::create(['name' => 'Pelanggan A']);
        $outletA = $this->outlet->id;
        $this->boot(); // usaha kedua, konteks pindah ke sana
        $b = $this->product(['name' => 'Punya B']);
        $t = $this->userToken($this->owner);
        $this->withToken($t)->getJson('/api/r/products')->assertOk()->assertJsonMissing(['name' => 'Rahasia A']);
        $this->withToken($t)->putJson("/api/r/products/{$a->id}", ['name' => 'Diganti'])->assertStatus(404);
        $this->withToken($t)->getJson("/api/customers/{$c->id}")->assertStatus(404);
        $this->withToken($t)->getJson("/api/reports/ringkasan?outlet=$outletA")->assertStatus(403);
        $this->withToken($t)->postJson('/api/r/dining_tables', ['outlet_id' => $outletA, 'name' => 'X'])->assertStatus(422);
        $this->withToken($t)->postJson('/api/purchases', ['outlet_id' => $outletA, 'items' => [['product_id' => $b->id, 'qty_m' => 1000]]])->assertStatus(403);
        $this->ctx();
        $this->rejected($this->op('sale.create', $this->sale([[$b, 1]], ['outlet_id' => $outletA])), 'Outlet');
        $data = json_encode($this->withToken($this->deviceToken)->postJson('/api/sync/pull', [])->json());
        $this->assertStringNotContainsString('Rahasia A', $data);
        $this->assertStringNotContainsString('Pelanggan A', $data);
        $this->assertSame('Rahasia A', DB::table('products')->where('id', $a->id)->value('name'));
    }

    public function test_hak_akses_kantor(): void
    {
        $this->boot();
        $p = $this->product(['cost' => 7777]);
        $t = $this->userToken($this->cashier);
        $this->withToken($t)->getJson('/api/r/products')->assertOk()->assertJsonMissingPath('0.cost');
        $this->withToken($t)->putJson("/api/r/products/{$p->id}", ['price' => 1])->assertStatus(403);
        $this->withToken($t)->getJson('/api/reports/laba_rugi')->assertStatus(403);
        $this->withToken($t)->getJson('/api/backup')->assertStatus(403);
        // Manajer tidak bisa mengangkat dirinya atau orang lain menjadi pemilik.
        $this->ctx();
        $own = Role::where('name', 'Pemilik')->value('id');
        $m = $this->userToken($this->manager);
        $this->withToken($m)->putJson("/api/r/users/{$this->manager->id}", ['role_id' => $own])->assertStatus(403);
        $this->withToken($m)->postJson('/api/r/users', ['name' => 'X', 'role_id' => $own])->assertStatus(403);
        $this->withToken($m)->putJson("/api/r/users/{$this->owner->id}", ['pin' => '739164'])->assertStatus(403);
        // Harga modal tidak ikut terkirim ke perangkat kasir.
        $this->assertStringNotContainsString('7777', json_encode($this->withToken($this->deviceToken)->postJson('/api/sync/pull', [])->json()));
    }

    public function test_pembelian_bertahap_hpp_rata_rata_dan_utang(): void
    {
        $this->boot();
        $this->ctx();
        $p = $this->product(['cost' => 0], 10, 1000);
        $q = $this->product([], 0, 0);
        $po = InventoryDocs::savePurchase(['outlet_id' => $this->outlet->id, 'shipping' => 1000, 'items' => [['product_id' => $p->id, 'qty_m' => 2000, 'factor_m' => 10000, 'unit' => 'dus', 'cost' => 20000], ['product_id' => $q->id, 'qty_m' => 3000, 'cost' => 3333]]]);
        $this->assertSame(50999, $po->total);
        InventoryDocs::receive($po, [$po->items[0]['id'] => ['qty_m' => 1000]]);
        $this->assertSame(20000, $this->qty($p));
        $po = InventoryDocs::receive($po);
        $this->assertSame('diterima', $po->status);
        $this->assertSame(30000, $this->qty($p));
        $this->assertSame(3000, $this->qty($q));
        $this->assertSame(-50999, $this->balance('2101'));
        $avg = Stock::where('product_id', $p->id)->value('avg_cost');
        $this->assertEqualsWithDelta((10 * 1000 + 40000 * 50999 / 49999) / 30, $avg, 2);
        InventoryDocs::payPurchase($po, 50999, 'transfer', '2026-12-24');
        $this->assertSame(0, $this->balance('2101'));
        $this->assertBooks();
    }

    public function test_transfer_opname_produksi_rusak(): void
    {
        $this->boot();
        $this->ctx();
        $o2 = Outlet::create(['name' => 'Cabang', 'code' => 'B']);
        $tepung = $this->product(['type' => 'bahan', 'name' => 'Tepung'], 100, 10);
        $roti = $this->product(['name' => 'Roti', 'components' => [['product_id' => $tepung->id, 'qty_m' => 7000]]]);
        $do = fn ($d) => InventoryDocs::process(InventoryDocs::saveDoc($d + ['outlet_id' => $this->outlet->id]));
        $do(['type' => 'produksi', 'items' => [['product_id' => $roti->id, 'qty_m' => 3000]]]);
        $this->assertSame([79000, 3000], [$this->qty($tepung), $this->qty($roti)]);
        $t = $do(['type' => 'transfer', 'to_outlet_id' => $o2->id, 'items' => [['product_id' => $roti->id, 'qty_m' => 2000]]]);
        $this->assertSame('dikirim', $t->status);
        $this->assertSame(0, $this->qty($roti, $o2));
        InventoryDocs::process($t);
        $this->assertSame(2000, $this->qty($roti, $o2));
        $do(['type' => 'opname', 'items' => [['product_id' => $tepung->id, 'qty_m' => 75000]]]);
        $do(['type' => 'rusak', 'items' => [['product_id' => $tepung->id, 'qty_m' => 5000]]]);
        $this->assertSame(70000, $this->qty($tepung));
        $this->assertSame(90, $this->balance('5205'));
        $this->assertBooks();
    }

    public function test_batch_kedaluwarsa_dulu_keluar_dulu(): void
    {
        $this->boot();
        $this->ctx();
        $p = $this->product(['track_batch' => true]);
        foreach ([['LAMA', '2027-01-05'], ['BARU', '2027-06-01']] as [$b, $e]) {
            InventoryDocs::receive(InventoryDocs::savePurchase(['outlet_id' => $this->outlet->id, 'items' => [['product_id' => $p->id, 'qty_m' => 5000, 'cost' => 100, 'batch_no' => $b, 'expires_on' => $e]]]));
        }
        $this->ok($this->op('sale.create', $this->sale([[$p, 6]])));
        $this->assertSame(['BARU' => 4000, 'LAMA' => 0], \App\Models\StockBatch::orderBy('batch_no')->pluck('qty_m', 'batch_no')->all());
    }

    public function test_tarik_data_bertahap_dan_hanya_perubahan(): void
    {
        $this->boot();
        for ($i = 0; $i < 12; $i++) {
            $this->product(['name' => "P$i"]);
        }
        $r = SyncService::pull($this->device, []);
        $this->assertCount(12, $r['data']['products']);
        $r2 = SyncService::pull($this->device, $r['cursors']);
        $this->assertSame([], $r2['data']);
        Ctx::clearRev(); // uji berjalan dalam satu transaksi, jadi nomor revisi harus dilepas sendiri
        $p = Product::first();
        $p->update(['price' => 999]);
        Product::where('name', 'P5')->first()->delete();
        $r3 = SyncService::pull($this->device, $r2['cursors']);
        $this->assertCount(2, $r3['data']['products']);
        $this->assertCount(1, array_filter($r3['data']['products'], fn ($x) => isset($x['_del'])));
        $this->assertSame(['products'], array_keys($r3['data']));
    }

    public function test_impor_laporan_dan_semua_halaman_kantor(): void
    {
        $u = AuthController::build(['business' => 'x', 'name' => 'y'], false);
        $t = DB::transaction(fn () => \App\Services\DemoData::make('resto'));
        $this->owner = $t;
        $this->ctx();
        $o = Outlet::first();
        $tok = $this->userToken($t);
        $r = $this->withToken($tok)->postJson('/api/products/import', ['outlet_id' => $o->id, 'rows' => [['name' => 'Impor A', 'price' => 5000, 'cost' => 3000, 'stock' => 12, 'category' => 'Baru'], ['name' => '', 'price' => 1], ['name' => 'Impor A', 'price' => 5500]]])->assertOk()->json();
        $this->assertSame([1, 1, 1], [$r['new'], $r['updated'], count($r['errors'])]);
        foreach (\App\Services\Reports::NAMES as $n) {
            $this->withToken($tok)->getJson("/api/reports/$n?from=2026-01-01&to=2030-01-01")->assertOk();
        }
        foreach (['dashboard', 'forecast', 'audit', 'orders', 'purchases', 'stock-docs', 'devices', 'gift-cards', 'audience', 'secrets', 'api-keys', 'expenses', 'bank', 'attendance', 'serials', 'sync/rejected', 'me'] as $x) {
            $this->withToken($tok)->getJson("/api/$x")->assertOk();
        }
        foreach (['products', 'categories', 'stations', 'price_levels', 'modifier_groups', 'suppliers', 'customers', 'customer_tiers', 'promos', 'vouchers', 'dining_tables', 'bookings', 'roles', 'users', 'outlets', 'work_schedules', 'sales_targets', 'accounts', 'webhooks'] as $x) {
            $this->withToken($tok)->getJson("/api/r/$x")->assertOk();
        }
        $this->withToken($tok)->postJson('/api/payroll', ['period' => '2026-12'])->assertOk();
        $b = $this->withToken($tok)->get('/api/backup')->assertOk()->streamedContent();
        $j = json_decode($b, true);
        $this->assertNotEmpty($j['orders']);
        $this->assertStringNotContainsString('pin_key', $b);
        $this->ctx();
        $this->assertTrue(\App\Services\Reports::neraca(['from' => '2026-01-01', 'to' => '2030-01-01', 'outlets' => [$o->id]])['balanced']);
    }

    public function test_janji_temu_tidak_bertabrakan(): void
    {
        $this->boot(['booking_open' => true]);
        $s = $this->product(['type' => 'jasa', 'duration_min' => 60]);
        $u = '/api/p/janji/'.Ctx::business()->slug;
        $b = fn ($at) => ['name' => 'A', 'phone' => '0812', 'product_id' => $s->id, 'staff_id' => $this->cashier->id, 'starts_at' => $at];
        $day = now()->addDays(2)->format('Y-m-d');
        $this->postJson($u, $b("{$day}T03:00:00Z"))->assertOk();
        $this->postJson($u, $b("{$day}T03:30:00Z"))->assertStatus(422);
        $this->postJson($u, $b("{$day}T04:00:00Z"))->assertOk();
    }

    public function test_webhook_menolak_jaringan_dalam(): void
    {
        $this->boot();
        foreach (['http://contoh.com/x', 'https://127.0.0.1/x', 'https://10.0.0.5/x', 'https://169.254.169.254/latest'] as $u) {
            $this->as($this->owner)->postJson('/api/r/webhooks', ['url' => $u, 'events' => ['stok.tipis']])->assertStatus(422);
        }
    }
}
