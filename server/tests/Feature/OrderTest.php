<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\PaymentIntent;
use App\Support\Ctx;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class OrderTest extends TestCase
{
    private function line($p, int $q = 1, int $rev = 1, ?string $id = null, array $x = []): array
    {
        return $x + ['id' => $id ?? (string) Str::uuid7(), 'product_id' => $p->id, 'name' => $p->name, 'qty_m' => $q * 1000, 'price' => $p->price, 'line_rev' => $rev];
    }

    public function test_dua_pelayan_menambah_pesanan_meja_yang_sama(): void
    {
        $this->boot();
        $p = $this->product();
        $id = (string) Str::uuid7();
        $w = $this->staff('Pelayan', 'Pelayan');
        $a = $this->line($p);
        $b = $this->line($p, 2);
        $base = ['id' => $id, 'no' => 'M1', 'outlet_id' => $this->outlet->id, 'cfg' => []];
        $this->ok($this->op('order.put', $base + ['lines' => [$a]], $w));
        [, $this->deviceToken] = $this->device(); // perangkat lain, belum melihat baris a
        $r = $this->ok($this->op('order.put', $base + ['lines' => [$b]], $w));
        $this->assertCount(2, $r['items']);
        $this->assertSame(30000, $r['total']);
        // Kiriman lama tidak menimpa perubahan yang lebih baru.
        $this->ok($this->op('order.put', $base + ['lines' => [['qty_m' => 5000, 'line_rev' => 9] + $a]], $w));
        $r = $this->ok($this->op('order.put', $base + ['lines' => [['qty_m' => 1000, 'line_rev' => 3] + $a]], $w));
        $this->assertSame(5000, collect($r['items'])->firstWhere('id', $a['id'])['qty_m']);
        // Kasir yang belum melihat tambahan tidak bisa menutup bill diam-diam.
        $this->rejected($this->op('sale.create', $this->sale([], ['id' => $id, 'lines' => [$b], 'totals' => ['total' => 20000, 'rounding' => 0], 'payments' => [['id' => (string) Str::uuid7(), 'method' => 'tunai', 'amount' => 20000]]])), 'tambahan');
        $this->rejected($this->op('sale.create', $this->sale([[$p, 1]]), $w), 'hak');
        $this->assertSame('buka', Order::find($id)->status);
    }

    public function test_membatalkan_barang_yang_sudah_dimasak_tercatat(): void
    {
        $this->boot();
        $p = $this->product();
        $l = $this->line($p, 1, 1, null, ['sent_at' => now()->toIso8601ZuluString(), 'kitchen' => 'antre']);
        $b = ['id' => (string) Str::uuid7(), 'no' => 'M2', 'outlet_id' => $this->outlet->id, 'cfg' => []];
        $this->ok($this->op('order.put', $b + ['lines' => [$l]]));
        $this->ok($this->op('order.status', ['order_id' => $b['id'], 'line_ids' => [$l['id']], 'status' => 'siap'], $this->staff('Koki', 'Dapur')));
        // Simpan ulang dari kasir dengan tahap lama tidak memundurkan dapur.
        $r = $this->ok($this->op('order.put', $b + ['lines' => [['line_rev' => 2, 'kitchen' => 'antre'] + $l]]));
        $this->assertSame('siap', $r['items'][0]['kitchen']);
        $this->ok($this->op('order.put', $b + ['lines' => [['line_rev' => 3, 'voided' => true] + $l]]));
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'batal_item')->where('warn', true)->count());
    }

    public function test_uang_muka_lalu_pelunasan(): void
    {
        $this->boot();
        $p = $this->product(['price' => 100000], 3, 50000);
        $l = $this->line($p);
        $b = ['id' => (string) Str::uuid7(), 'no' => 'PO1', 'kind' => 'preorder', 'outlet_id' => $this->outlet->id, 'cfg' => []];
        $this->ok($this->op('order.put', $b + ['lines' => [$l]]));
        $dp = ['id' => (string) Str::uuid7(), 'method' => 'transfer', 'amount' => 30000];
        $this->ok($op = $this->op('order.deposit', ['order_id' => $b['id'], 'payment' => $dp]));
        $this->push($op);
        $this->rejected($this->op('order.deposit', ['order_id' => $b['id'], 'payment' => ['id' => (string) Str::uuid7(), 'method' => 'tunai', 'amount' => 80000]]), 'melebihi');
        $this->assertSame(-30000, $this->balance('2103'));
        $o = $this->ok($this->op('sale.create', $b + $this->sale([], ['lines' => [$l], 'totals' => ['total' => 100000, 'rounding' => 0], 'payments' => [['id' => (string) Str::uuid7(), 'method' => 'tunai', 'amount' => 70000]]])));
        $this->assertSame('selesai', $o['status']);
        $this->assertSame(0, $this->balance('2103'));
        $this->assertSame(30000, $this->balance('1102'));
        $this->assertSame(70000, $this->balance('1101'));
        $this->assertBooks();
    }

    public function test_pembayaran_demo_tidak_pernah_melunasi_usaha_sungguhan(): void
    {
        $this->boot();
        $this->as($this->owner)->postJson('/api/settings', ['settings' => ['payment_provider' => 'demo']])->assertStatus(422);
        Ctx::set($this->owner->business_id ? \App\Models\Business::find($this->owner->business_id) : null);
        Ctx::business()->update(['settings' => ['payment_provider' => 'demo']]); // dipaksa lewat database
        $p = $this->product();
        $b = ['id' => (string) Str::uuid7(), 'no' => 'Q1', 'outlet_id' => $this->outlet->id, 'cfg' => []];
        $l = $this->line($p);
        $this->ok($this->op('order.put', $b + ['lines' => [$l]]));
        $this->withToken($this->deviceToken)->postJson('/api/payments/intents', ['order_id' => $b['id'], 'amount' => 10000])->assertStatus(422);
        Ctx::set(\App\Models\Business::first());
        $i = PaymentIntent::create(['outlet_id' => $this->outlet->id, 'order_id' => $b['id'], 'provider' => 'demo', 'amount' => 10000, 'external_id' => 'x', 'status' => 'menunggu']);
        $this->withToken($this->deviceToken)->postJson("/api/payments/intents/{$i->id}/simulate")->assertStatus(403);
        Ctx::set(\App\Models\Business::first());
        $i->update(['status' => 'lunas']); // bahkan bila barisnya dipalsukan
        $this->rejected($this->op('sale.create', $b + $this->sale([], ['lines' => [$l], 'totals' => ['total' => 10000, 'rounding' => 0], 'payments' => [['id' => (string) Str::uuid7(), 'method' => 'qris_dinamis', 'amount' => 10000, 'intent_id' => $i->id]]])), 'pembayaran uji');
    }

    public function test_qris_dinamis_midtrans_hanya_lunas_dari_jawaban_midtrans(): void
    {
        $this->boot(['payment_provider' => 'midtrans']);
        $biz = Ctx::business();
        $biz->update(['secrets' => ['midtrans' => ['server_key' => 'SK']]]);
        $p = $this->product();
        $b = ['id' => (string) Str::uuid7(), 'no' => 'Q1', 'outlet_id' => $this->outlet->id, 'cfg' => []];
        $l = $this->line($p);
        $this->ok($this->op('order.put', $b + ['lines' => [$l]]));
        $state = ['transaction_status' => 'pending', 'gross_amount' => '10000.00'];
        Http::fake(function ($r) use (&$state) {
            if (str_ends_with($r->url(), '/v2/charge')) {
                return Http::response(['status_code' => '201', 'qr_string' => '000201QR', 'transaction_id' => 'T1']);
            }

            return Http::response($state + ['order_id' => explode('/', parse_url($r->url(), PHP_URL_PATH))[2]]);
        });
        $i = $this->withToken($this->deviceToken)->postJson('/api/payments/intents', ['order_id' => $b['id'], 'amount' => 10000])->assertOk()->json();
        $pay = $b + $this->sale([], ['lines' => [$l], 'totals' => ['total' => 10000, 'rounding' => 0], 'payments' => [['id' => (string) Str::uuid7(), 'method' => 'qris_dinamis', 'amount' => 10000, 'intent_id' => $i['id']]]]);
        Ctx::set($biz);
        $this->rejected($this->op('sale.create', $pay), 'belum lunas');
        $ext = PaymentIntent::first()->external_id;
        $body = ['order_id' => $ext, 'status_code' => '200', 'gross_amount' => '10000.00', 'transaction_status' => 'settlement'];
        $this->postJson("/api/hook/midtrans/{$biz->id}", $body + ['signature_key' => 'palsu'])->assertStatus(403);
        // Tanda tangan benar, tetapi Midtrans sendiri bilang masih menunggu.
        $sig = $body + ['signature_key' => hash('sha512', $ext.'200'.'10000.00'.'SK')];
        $this->postJson("/api/hook/midtrans/{$biz->id}", $sig)->assertOk();
        Ctx::set($biz);
        $this->assertSame('menunggu', PaymentIntent::first()->status);
        $state = ['transaction_status' => 'settlement', 'gross_amount' => '1000.00']; // dibayar kurang
        $this->postJson("/api/hook/midtrans/{$biz->id}", $sig)->assertOk();
        Ctx::set($biz);
        $this->assertSame('menunggu', PaymentIntent::first()->status);
        $state = ['transaction_status' => 'settlement', 'gross_amount' => '10000.00'];
        $this->postJson("/api/hook/midtrans/{$biz->id}", $sig)->assertOk();
        Ctx::set($biz);
        $this->assertSame('lunas', PaymentIntent::first()->status);
        $this->ok($this->op('sale.create', $pay));
        $other = ['id' => (string) Str::uuid7(), 'no' => 'Q2', 'outlet_id' => $this->outlet->id, 'cfg' => []];
        $this->rejected($this->op('sale.create', $other + $this->sale([[$p, 1]], ['payments' => $pay['payments']])));
        $this->assertBooks();
    }

    public function test_pesanan_publik_memakai_harga_server(): void
    {
        $this->boot(['store_open' => true]);
        $g = \App\Models\ModifierGroup::create(['name' => 'Gula', 'min_select' => 1, 'max_select' => 1, 'options' => [['id' => 'a', 'name' => 'Normal', 'price' => 0], ['id' => 'b', 'name' => 'Aren', 'price' => 3000]]]);
        $p = $this->product(['price' => 15000, 'modifier_group_ids' => [$g->id]]);
        $slug = Ctx::business()->slug;
        $u = "/api/p/toko/$slug";
        $this->getJson($u)->assertOk()->assertJsonMissing(['cost' => 0])->assertJsonPath('products.0.price', 15000);
        $body = ['name' => 'Tamu', 'phone' => '0812 3456 789', 'items' => [['product_id' => $p->id, 'qty' => 2, 'price' => 1, 'modifier_ids' => ['b']]]];
        $r = $this->postJson($u, $body)->assertOk()->json();
        $this->assertSame(36000, $r['total']);
        $this->postJson($u, ['items' => [['product_id' => $p->id, 'qty' => 1]]] + $body)->assertStatus(422);
        $this->getJson("/api/p/struk/{$r['token']}")->assertOk()->assertJsonPath('totals.total', 36000)->assertJsonMissingPath('totals.cogs');
        $this->getJson('/api/p/struk/ngawur')->assertStatus(404);
    }
}
