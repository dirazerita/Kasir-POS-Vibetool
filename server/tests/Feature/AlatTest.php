<?php

namespace Tests\Feature;

use App\Models\PaymentIntent;
use App\Support\Ctx;
use Illuminate\Http\Client\Request as Req;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Mesin EDC, pengeras suara pembayaran, dan jaringan lokal. */
class AlatTest extends TestCase
{
    private function edc(array $set = []): array
    {
        $this->boot($set + ['edc_provider' => 'xendit_edc']);
        $b = Ctx::business();
        $b->secrets = ['xendit_edc' => ['secret_key' => 'kunci-uji', 'callback_token' => 'token-uji']];
        $b->save();
        $this->device->update(['edc_terminal' => 'T123']);
        $this->openShift();
        $p = $this->product(['price' => 150000], 5, 1000);
        $sale = $this->sale([[$p, 1]], ['payments' => []]);
        $this->ok($this->op('order.put', $sale));

        return [$sale, $b];
    }

    private function dev(string $method, string $url, array $d = [])
    {
        $b = Ctx::business();
        $r = $this->withToken($this->deviceToken)->json($method, $url, $d);
        Ctx::set($b->refresh());

        return $r;
    }

    public function test_edc_hanya_lunas_dari_jawaban_penyedia(): void
    {
        [$sale, $b] = $this->edc();
        $sesi = 'ACTIVE';
        $bayar = ['status' => 'SUCCEEDED', 'amount' => 150000, 'currency' => 'IDR'];
        Http::preventStrayRequests();
        Http::fake([
            'https://terminal.xendit.co/v1/terminal/sessions' => Http::response(['payment_session_id' => 'ts-1', 'status' => 'ACTIVE']),
            'https://terminal.xendit.co/v1/terminal/sessions/ts-1' => function () use (&$sesi) { return Http::response(['status' => $sesi, 'latest_payment_id' => 'tp-1']); },
            'https://terminal.xendit.co/v1/terminal/payments/tp-1' => function () use (&$bayar) { return Http::response($bayar); },
        ]);
        $i = $this->dev('POST', '/api/payments/intents', ['order_id' => $sale['id'], 'amount' => 150000, 'kind' => 'edc'])->assertOk()->json();
        Http::assertSent(fn (Req $r) => $r['amount'] === 150000 && $r['channel_properties']['terminal_id'] === 'T123' && $r['reference_id'] !== '' && $r->hasHeader('idempotency-key'));
        $pay = fn (string $m) => ['payments' => [['id' => (string) \Illuminate\Support\Str::uuid7(), 'method' => $m, 'amount' => 150000, 'intent_id' => $i['id']]]] + $sale;
        $this->rejected($this->op('sale.create', $pay('edc')), 'belum lunas');
        $this->assertSame('menunggu', $this->dev('GET', "/api/payments/intents/{$i['id']}")->json('status'));
        // Nilai yang tidak sama tidak melunasi.
        $sesi = 'COMPLETED';
        $bayar['amount'] = 15000;
        $this->assertSame('menunggu', $this->dev('GET', "/api/payments/intents/{$i['id']}")->json('status'));
        $bayar['amount'] = 150000;
        $ext = PaymentIntent::sole()->external_id;
        $this->postJson("/api/hook/xendit_edc/{$b->id}", ['event' => 'terminal_session.completed', 'data' => ['reference_id' => $ext]], ['x-callback-token' => 'palsu'])->assertStatus(403);
        Ctx::set($b);
        $this->assertSame('menunggu', PaymentIntent::sole()->status);
        $this->postJson("/api/hook/xendit_edc/{$b->id}", ['event' => 'terminal_session.completed', 'data' => ['reference_id' => $ext]], ['x-callback-token' => 'token-uji'])->assertOk();
        Ctx::set($b);
        $this->assertSame('lunas', PaymentIntent::sole()->status);
        // Persetujuan kartu tidak bisa dipakai sebagai QRIS.
        $this->rejected($this->op('sale.create', $pay('qris_dinamis')), 'tidak cocok');
        $this->ok($this->op('sale.create', $pay('edc')));
        $this->assertBooks();
        // Pengeras suara hanya membaca yang sudah dipastikan.
        $this->assertSame([150000], array_column($this->dev('GET', '/api/payments/recent?after='.now()->subMinute()->toIso8601ZuluString())->assertOk()->json('rows'), 'amount'));
    }

    public function test_mode_uji_tidak_menyelesaikan_penjualan_sungguhan(): void
    {
        [$sale, $b] = $this->edc(['edc_sandbox' => true]);
        Http::preventStrayRequests();
        Http::fake(['https://terminal-dev.xendit.co/v1/terminal/sessions' => Http::response(['payment_session_id' => 'ts-1']), 'https://terminal-dev.xendit.co/v1/terminal/sessions/*' => Http::response(['status' => 'COMPLETED', 'latest_payment_id' => 'tp-1']), 'https://terminal-dev.xendit.co/v1/terminal/payments/*' => Http::response(['status' => 'SUCCEEDED', 'amount' => 150000])]);
        $i = $this->dev('POST', '/api/payments/intents', ['order_id' => $sale['id'], 'amount' => 150000, 'kind' => 'edc'])->assertOk()->json();
        $this->assertSame('lunas', $this->dev('GET', "/api/payments/intents/{$i['id']}")->json('status'));
        $this->rejected($this->op('sale.create', ['payments' => [['id' => (string) \Illuminate\Support\Str::uuid7(), 'method' => 'edc', 'amount' => 150000, 'intent_id' => $i['id']]]] + $sale), 'pembayaran uji');
        $this->assertSame([], $this->dev('GET', '/api/payments/recent?after='.now()->subMinute()->toIso8601ZuluString())->json('rows'));
        $this->as($this->owner)->postJson('/api/settings', ['settings' => ['edc_provider' => 'demo']])->assertStatus(422);
    }

    public function test_kunci_jaringan_lokal_per_outlet(): void
    {
        $this->boot();
        $pull = fn () => $this->dev('POST', '/api/sync/pull', ['cursors' => []])->assertOk()->json('lan');
        $a = $pull();
        $this->assertSame(64, strlen($a['key']));
        $this->assertNull($a['hub']);
        $this->dev('POST', '/api/device/lan', ['addr' => '8.8.8.8:8765'])->assertStatus(422);
        $this->dev('POST', '/api/device/lan', ['addr' => '192.168.1.5:8765'])->assertOk();
        $this->assertSame('192.168.1.5:8765', $pull()['hub']);
        // Perangkat yang dicabut tidak bisa membaca pesan baru.
        [$lain] = $this->device();
        $lain->update(['revoked_at' => now()]);
        $this->assertNotSame($a['key'], $pull()['key']);
        $this->assertSame(1, DB::table('devices')->whereNotNull('lan_addr')->count());
    }

    public function test_catatan_dapur_yang_mendahului_pesanannya_menunggu(): void
    {
        $this->boot();
        $this->openShift();
        $p = $this->product();
        $sale = $this->sale([[$p, 1]], ['payments' => []]);
        $st = $this->op('order.status', ['order_id' => $sale['id'], 'line_ids' => [$sale['lines'][0]['id']], 'status' => 'masak', 'at' => now()->toIso8601ZuluString()]);
        $r = $this->push(['lan' => 1] + $st, $this->op('cash.move', ['id' => (string) \Illuminate\Support\Str::uuid7(), 'shift_id' => $this->shiftId, 'type' => 'masuk', 'amount' => 1000, 'reason' => 'uji'], $this->owner));
        $this->assertSame(['tunggu', 'ok'], array_column($r, 'status'));
        $this->ok($this->op('order.put', $sale));
        $this->ok(['lan' => 1] + $st);
        $this->assertSame('masak', DB::table('order_items')->value('kitchen'));
        // Tanpa tanda jaringan lokal, pesanan yang tidak dikenal tetap ditolak.
        $this->rejected($this->op('order.status', ['order_id' => (string) \Illuminate\Support\Str::uuid7(), 'stage' => 'siap']));
    }
}
