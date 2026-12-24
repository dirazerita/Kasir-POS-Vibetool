<?php

namespace Tests\Feature;

use App\Models\BroadcastItem;
use App\Models\Business;
use App\Models\Chat;
use App\Models\ChatMessage;
use App\Models\Customer;
use App\Models\Order;
use App\Models\PpobTx;
use App\Models\Shipment;
use App\Services\Broadcasts;
use App\Services\Ppob;
use App\Support\Ctx;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Client\Request as Req;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Tests\TestCase;

/** PPOB, kurir, promosi, percakapan, dan AI. Semua penyedia dipalsukan; tidak ada yang benar-benar dihubungi. */
class SambunganTest extends TestCase
{
    private Business $b;

    protected function siap(array $set, array $secrets = [], bool $demo = false): void
    {
        Http::preventStrayRequests();
        $this->boot($set, $demo);
        $this->b = Ctx::business();
        $this->b->update(['secrets' => $secrets]);
        $this->openShift();
    }

    private function own(string $m, string $url, array $d = [])
    {
        $r = $this->as($this->owner)->json($m, $url, $d);
        Ctx::set($this->b->refresh());

        return $r;
    }

    private function dev(string $m, string $url, array $d = [])
    {
        $r = $this->withToken($this->deviceToken)->json($m, $url, $d);
        Ctx::set($this->b->refresh());

        return $r;
    }

    // ------------------------------------------------------------------ PPOB

    private function pulsa(string $no, array $set = [], int $cost = 10000): array
    {
        $this->siap($set + ['ppob_provider' => 'digiflazz'], ['digiflazz' => ['username' => 'u', 'api_key' => 'k', 'webhook_secret' => 'rahasia']]);
        $p = $this->product(['price' => 12000, 'cost' => $cost, 'type' => 'ppob', 'track_stock' => false, 'ppob_sku' => 'xl10', 'ppob_kind' => 'prabayar']);

        return [$p, $this->sale([[$p, 1, ['meta' => ['customer_no' => $no]]]])];
    }

    public function test_ppob_dibeli_sekali_sesudah_penjualan_tersimpan(): void
    {
        [$p, $sale] = $this->pulsa('087800001233');
        $jawab = ['status' => 'Pending', 'message' => 'Transaksi Pending'];
        Http::fake(['https://api.digiflazz.com/v1/transaction' => function () use (&$jawab) { return Http::response(['data' => $jawab]); }]);
        $op = $this->op('sale.create', $sale);
        $this->ok($op);
        $this->ok($op);
        Http::assertNothingSent();
        $t = PpobTx::sole();
        $this->assertSame('menunggu', $this->dev('POST', "/api/ppob/jalan/{$sale['id']}")->assertOk()->json('0.status'));
        $this->dev('POST', "/api/ppob/jalan/{$sale['id']}");
        Http::assertSentCount(1); // ditekan dua kali tetap satu permintaan per menit
        Http::assertSent(fn (Req $r) => $r['sign'] === md5('uk'.$t->ref_id) && $r['ref_id'] === $t->ref_id && $r['max_price'] === 12000 && ! isset($r['testing']));
        // Selama diproses tidak bisa dibatalkan.
        $this->rejected($this->op('sale.void', ['order_id' => $sale['id'], 'reason' => 'x', 'approvals' => [$this->approve($this->manager, 'void', $sale['id'])]]), 'masih diproses');
        // Kabar dari webhook: tanda tangan salah ditolak.
        $body = json_encode(['data' => ['ref_id' => $t->ref_id, 'customer_no' => '087800001233', 'status' => 'Sukses', 'sn' => 'SN-123', 'price' => 10400, 'message' => 'Sukses']]);
        $kirim = fn (string $sig) => $this->call('POST', "/api/hook/digiflazz/{$this->b->id}", [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X-Hub-Signature' => $sig], $body);
        $kirim('sha1=salah')->assertStatus(403);
        Ctx::set($this->b);
        $this->assertSame('menunggu', $t->refresh()->status);
        $kirim('sha1='.hash_hmac('sha1', $body, 'rahasia'))->assertOk();
        $kirim('sha1='.hash_hmac('sha1', $body, 'rahasia'))->assertOk();
        Ctx::set($this->b);
        $this->assertSame(['sukses', 'SN-123', 10400], [$t->refresh()->status, $t->sn, $t->cost]);
        $o = Order::with('items')->find($sale['id']);
        $this->assertSame([10400, 10400, 'SN-123'], [$o->cogs, $o->items[0]->cogs, $o->items[0]->meta['sn']]);
        $this->assertSame(10400, $this->balance('5101'));
        $this->assertBooks();
        $this->rejected($this->op('sale.refund', ['id' => (string) Str::uuid7(), 'order_id' => $sale['id'], 'reason' => 'x', 'lines' => [['line_id' => $sale['lines'][0]['id'], 'qty_m' => 1000]], 'payouts' => [['method' => 'tunai', 'amount' => 12000]], 'approvals' => []], $this->owner), 'sudah terkirim');
    }

    public function test_ppob_gagal_ditandai_dan_putus_sambungan_tidak_membeli_ulang(): void
    {
        [$p, $sale] = $this->pulsa('087800001232');
        $putus = true;
        Http::fake(['https://api.digiflazz.com/v1/transaction' => function () use (&$putus) {
            if ($putus) {
                throw new \Illuminate\Http\Client\ConnectionException('putus');
            }

            return Http::response(['data' => ['status' => 'Gagal', 'rc' => '40', 'message' => 'Nomor salah', 'price' => 0]]);
        }]);
        $this->ok($this->op('sale.create', $sale));
        $this->assertSame('menunggu', $this->dev('POST', "/api/ppob/jalan/{$sale['id']}")->json('0.status'));
        $putus = false;
        $this->travel(70)->seconds();
        $this->artisan('pos:ppob')->assertSuccessful();
        Ctx::set($this->b);
        $this->assertSame('gagal', PpobTx::sole()->status);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'ppob_gagal')->count());
        // Setelah gagal, uangnya bisa dikembalikan.
        $this->ok($this->op('sale.refund', ['id' => (string) Str::uuid7(), 'order_id' => $sale['id'], 'shift_id' => $this->shiftId, 'reason' => 'gagal', 'lines' => [['line_id' => $sale['lines'][0]['id'], 'qty_m' => 1000]], 'payouts' => [['method' => 'tunai', 'amount' => 12000]]], $this->owner));
        $this->assertBooks();
    }

    public function test_ppob_mode_uji_harga_rugi_dan_tagihan(): void
    {
        [$p, $sale] = $this->pulsa('087800001230', ['ppob_sandbox' => true]);
        $this->rejected($this->op('sale.create', $sale), 'mode uji');
        Ctx::business()->update(['settings' => ['ppob_provider' => 'digiflazz']]);
        $p->update(['cost' => 15000]);
        $this->rejected($this->op('sale.create', $sale), 'di bawah harga beli');
        $this->own('POST', '/api/settings', ['settings' => ['ppob_provider' => 'demo']])->assertStatus(422);
        $pln = $this->product(['price' => 2500, 'cost' => 0, 'type' => 'ppob', 'track_stock' => false, 'open_price' => true, 'ppob_sku' => 'plnpasca', 'ppob_kind' => 'pascabayar']);
        Http::fake(['https://api.digiflazz.com/v1/transaction' => fn (Req $r) => Http::response(['data' => ['status' => 'Sukses', 'rc' => '00', 'message' => 'ok', 'customer_name' => 'BUDI', 'price' => 101500, 'selling_price' => 103000, 'sn' => 'S1', 'cmd' => $r['commands']]])]);
        $q = $this->dev('POST', '/api/ppob/cek', ['product_id' => $pln->id, 'customer_no' => '530000000001'])->assertOk()->json();
        $this->assertSame(['BUDI', 104000], [$q['name'], $q['price']]);
        $jual = fn (int $harga, string $ref) => $this->op('sale.create', $this->sale([[$pln, 1, ['price' => $harga, 'meta' => ['customer_no' => '530000000001', 'ppob_ref' => $ref]]]]));
        $this->rejected($jual(50000, $q['ref']), 'nilai tagihan berubah');
        $this->rejected($jual(104000, 'karangan'), 'dicek ulang');
        $o = $this->ok($jual(104000, $q['ref']));
        $this->dev('POST', "/api/ppob/jalan/{$o['id']}")->assertOk();
        Http::assertSent(fn (Req $r) => ($r['commands'] ?? '') === 'pay-pasca' && $r['ref_id'] === $q['ref']);
        $this->assertSame(['sukses', 101500], [PpobTx::sole()->status, PpobTx::sole()->cost]);
        $this->assertBooks();
    }

    // ------------------------------------------------------------------ kurir

    public function test_ongkir_dihitung_server_dan_kurir_dipesan_sekali(): void
    {
        $this->siap(['courier_provider' => 'biteship', 'courier_postal' => '60111', 'courier_phone' => '0812', 'store_open' => true], ['biteship' => ['api_key' => 'biteship_test.x', 'webhook_secret' => 'kunci']]);
        $this->outlet->update(['address' => 'Jalan Asal 1']);
        $p = $this->product(['price' => 50000, 'weight_g' => 700], 10, 1000);
        Http::fake([
            'https://api.biteship.com/v1/rates/couriers' => Http::response(['success' => true, 'pricing' => [['company' => 'jne', 'courier_code' => 'jne', 'courier_name' => 'JNE', 'courier_service_code' => 'reg', 'courier_service_name' => 'Reguler', 'type' => 'reg', 'price' => 18000, 'duration' => '2 - 3 days']]]),
            'https://api.biteship.com/v1/orders' => Http::response(['success' => true, 'id' => 'bs-1', 'status' => 'confirmed', 'price' => 18000, 'courier' => ['waybill_id' => 'RESI1', 'link' => 'https://track.biteship.com/x']]),
            'https://api.biteship.com/v1/orders/bs-1' => Http::response(['success' => true, 'id' => 'bs-1', 'status' => 'pickingUp']),
        ]);
        $slug = $this->b->slug;
        $isi = [['product_id' => $p->id, 'qty' => 2]];
        $this->postJson("/api/p/toko/$slug/ongkir", ['postal' => '40115', 'items' => $isi])->assertOk()->assertJsonPath('0.price', 18000)->assertJsonPath('0.id', 'jne:reg');
        Http::assertSent(fn (Req $r) => $r['items'][0]['weight'] === 700 && $r['items'][0]['quantity'] === 2 && $r['origin_postal_code'] === 60111 && $r->hasHeader('Authorization', 'biteship_test.x'));
        $beli = ['items' => $isi, 'name' => 'Ani', 'phone' => '0812999', 'address' => 'Jalan Tujuan 5 Bandung', 'postal' => '40115'];
        $this->postJson("/api/p/toko/$slug", $beli + ['courier' => 'jne:gratis'])->assertStatus(422);
        $o = $this->postJson("/api/p/toko/$slug", $beli + ['courier' => 'jne:reg', 'delivery_fee' => 0])->assertOk()->json();
        $this->assertSame(118000, $o['total']);
        Ctx::set($this->b);
        $id = Order::where('no', $o['no'])->value('id');
        $kirim = ['courier' => 'jne:reg', 'postal' => '40115', 'name' => 'Ani', 'phone' => '62812999', 'address' => 'Jalan Tujuan 5 Bandung'];
        $this->own('POST', "/api/orders/$id/kiriman", $kirim)->assertStatus(422); // belum ditegaskan
        $this->own('POST', "/api/orders/$id/kiriman", $kirim + ['confirm' => true])->assertOk()->assertJsonPath('waybill', 'RESI1');
        $this->own('POST', "/api/orders/$id/kiriman", $kirim + ['confirm' => true])->assertStatus(422);
        $this->assertSame(1, Shipment::count());
        $hook = fn (string $k) => $this->postJson("/api/hook/biteship/{$this->b->id}", ['event' => 'order.status', 'order_id' => 'bs-1', 'status' => 'delivered'], ['X-Kasir-Kunci' => $k]);
        $this->postJson("/api/hook/biteship/{$this->b->id}", [])->assertOk();
        $hook('salah')->assertStatus(403);
        $hook('kunci')->assertOk();
        Ctx::set($this->b);
        $this->assertSame('delivered', Shipment::sole()->status);
        $this->getJson('/api/p/struk/'.$o['token'])->assertOk()->assertJsonPath('shipment.waybill', 'RESI1');
    }

    // ------------------------------------------------------------------ promosi

    private function wa(array $set = []): void
    {
        $this->siap($set + ['wa_provider' => 'meta', 'promo_from' => 0, 'promo_to' => 21, 'timezone' => 'Asia/Jakarta'], ['whatsapp' => ['token' => 't', 'phone_number_id' => '111', 'waba_id' => '222', 'app_secret' => 'app']]);
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-24 05:00:00'));
    }

    private function template(string $body = 'Halo {{1}}. {{2}}', array $buttons = []): array
    {
        return ['data' => [['name' => 'promo', 'status' => 'APPROVED', 'category' => 'MARKETING', 'language' => 'id', 'components' => array_values(array_filter([['type' => 'BODY', 'text' => $body], $buttons ? ['type' => 'BUTTONS', 'buttons' => array_map(fn ($b) => ['type' => 'QUICK_REPLY', 'text' => $b], $buttons)] : null]))],
            ['name' => 'struk', 'status' => 'APPROVED', 'category' => 'UTILITY', 'language' => 'id', 'components' => []]]];
    }

    public function test_promosi_hanya_ke_yang_mengizinkan_dan_bisa_berhenti(): void
    {
        $this->wa();
        foreach ([['Ani', '62811', true], ['Budi', '62812', false], ['Cici', '62813', true], ['Dedi', null, true], ['Ani lagi', '62811', true]] as [$n, $t, $i]) {
            Customer::create(['name' => $n, 'phone' => $t, 'consent_marketing' => $i]);
        }
        $this->assertNotNull(Customer::where('name', 'Ani')->first()->consent_at);
        $n = 0;
        Http::fake(['https://graph.facebook.com/v26.0/222/message_templates*' => Http::response($this->template()), 'https://graph.facebook.com/v26.0/111/marketing_messages' => function () use (&$n) { return Http::response(['messages' => [['id' => 'wamid.'.++$n]]]); }, 'https://graph.facebook.com/v26.0/111/messages' => Http::response(['messages' => [['id' => 'balas']]])]);
        $d = ['name' => 'Akhir tahun', 'template' => 'promo', 'language' => 'id', 'params' => ['nama', 'link_berhenti'], 'confirm' => true];
        $this->own('POST', '/api/promosi/penerima', [])->assertOk()->assertJson(['count' => 2, 'consented' => 3, 'customers' => 4]);
        $this->own('POST', '/api/promosi', ['params' => ['nama', 'teks:Datang ya']] + $d)->assertStatus(422)->assertJsonFragment(['message' => 'Template ini tidak memberi cara berhenti. Tambahkan tombol Berhenti di template, atau isi salah satu bagiannya dengan tautan berhenti.']);
        $this->own('POST', '/api/promosi', ['confirm' => false] + $d)->assertStatus(422);
        $this->own('POST', '/api/promosi', ['template' => 'struk'] + $d)->assertStatus(422);
        $id = $this->own('POST', '/api/promosi', $d)->assertOk()->assertJsonPath('total', 2)->json('id');
        // Cici mencabut izin lewat tautan sebelum gilirannya.
        $cici = Customer::where('name', 'Cici')->first();
        $this->getJson('/api/p/berhenti/'.$cici->id.'.palsu')->assertStatus(404);
        $this->getJson('/api/p/berhenti/'.Broadcasts::stopToken($cici))->assertOk()->assertJsonPath('on', true);
        $this->postJson('/api/p/berhenti/'.Broadcasts::stopToken($cici))->assertOk();
        $this->artisan('pos:promosi');
        $this->artisan('pos:promosi');
        Ctx::set($this->b);
        $this->assertSame(1, $n);
        Http::assertSent(fn (Req $r) => str_ends_with($r->url(), 'marketing_messages') && $r['to'] === '62811' && $r['template']['components'][0]['parameters'][0]['text'] === 'Ani' && str_contains($r['template']['components'][0]['parameters'][1]['text'], '/berhenti/'));
        $this->assertSame('selesai', $this->own('GET', '/api/promosi')->json('0.status'));
        // Ani membalas STOP.
        $this->hook(['object' => 'whatsapp_business_account', 'entry' => [['changes' => [['value' => ['contacts' => [['wa_id' => '62811', 'profile' => ['name' => 'Ani']]], 'messages' => [['from' => '62811', 'id' => 'in1', 'timestamp' => (string) now()->timestamp, 'type' => 'button', 'button' => ['text' => 'Berhenti']]], 'statuses' => [['id' => 'wamid.1', 'status' => 'read'], ['id' => 'wamid.1', 'status' => 'delivered']]]]]]]]);
        $this->assertFalse(Customer::where('name', 'Ani')->first()->consent_marketing);
        $this->assertSame('dibaca', BroadcastItem::where('phone', '62811')->value('status'));
    }

    public function test_promosi_jam_tenang_jeda_dan_penolakan(): void
    {
        $this->wa(['promo_from' => 9, 'promo_to' => 20]);
        foreach (['62811', '62812', '62813'] as $t) {
            Customer::create(['name' => $t, 'phone' => $t, 'consent_marketing' => true]);
        }
        $kode = 131050;
        $n = 0;
        Http::fake(['https://graph.facebook.com/v26.0/222/*' => Http::response($this->template('Halo', ['Stop'])), 'https://graph.facebook.com/v26.0/111/marketing_messages' => function () use (&$kode, &$n) { $n++; return Http::response(['error' => ['code' => $kode, 'message' => 'tolak']], 400); }]);
        $id = $this->own('POST', '/api/promosi', ['name' => 'x', 'template' => 'promo', 'language' => 'id', 'params' => [], 'confirm' => true])->assertOk()->json('id');
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-24 15:00:00')); // 22.00 WIB
        $this->assertSame(0, Broadcasts::tick());
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-25 03:00:00')); // 10.00 WIB
        $this->own('POST', "/api/promosi/$id/jeda")->assertOk();
        $this->assertSame(0, Broadcasts::tick());
        $this->own('POST', "/api/promosi/$id/lanjut")->assertOk();
        Broadcasts::tick(1);
        $this->assertSame(1, Customer::where('consent_marketing', false)->count()); // WhatsApp bilang pelanggan ini sudah berhenti
        $kode = 131048;
        Broadcasts::tick(5);
        $this->assertSame(2, $n, 'berhenti begitu ditandai spam');
        $this->own('GET', '/api/promosi')->assertJsonPath('0.status', 'jeda');
        $this->own('POST', "/api/promosi/$id/batal")->assertOk();
        $this->assertSame(0, BroadcastItem::where('status', 'antre')->count());
        $this->as($this->cashier)->postJson('/api/promosi', [])->assertStatus(403);
    }

    // ------------------------------------------------------------------ percakapan

    private function hook(array $body, string $secret = 'app')
    {
        $raw = json_encode($body);
        $r = $this->call('POST', "/api/hook/meta/{$this->b->id}", [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', $raw, $secret)], $raw);
        Ctx::set($this->b->refresh());

        return $r;
    }

    private function pesan(string $text, string $id, string $from = '62855'): array
    {
        return ['object' => 'whatsapp_business_account', 'entry' => [['changes' => [['value' => ['contacts' => [['wa_id' => $from, 'profile' => ['name' => 'Eka']]], 'messages' => [['from' => $from, 'id' => $id, 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => $text]]]]]]]]];
    }

    public function test_percakapan_dijawab_sekali_dan_bisa_diambil_alih(): void
    {
        $this->wa(['store_open' => true, 'chat_hours' => 'Setiap hari 08.00 sampai 21.00']);
        $n = 0;
        Http::fake(['https://graph.facebook.com/v26.0/111/messages' => function () use (&$n) { return Http::response(['messages' => [['id' => 'out'.++$n]]]); }]);
        $v = \App\Services\Meta::verifyToken($this->b->id);
        $this->get("/api/hook/meta/{$this->b->id}?hub.mode=subscribe&hub.verify_token=$v&hub.challenge=123")->assertOk()->assertSee('123');
        $this->get("/api/hook/meta/{$this->b->id}?hub.mode=subscribe&hub.verify_token=x&hub.challenge=123")->assertStatus(403);
        $this->hook($this->pesan('jam buka?', 'm1'), 'palsu')->assertStatus(403);
        $this->assertSame(0, Chat::count());
        $this->hook($this->pesan('Jam buka kapan?', 'm1'))->assertOk();
        $this->hook($this->pesan('Jam buka kapan?', 'm1'))->assertOk();
        $c = Chat::sole();
        $this->assertSame(['pelanggan', 'bot'], ChatMessage::orderBy('created_at')->orderBy('id')->pluck('by')->all());
        Http::assertSent(fn (Req $r) => $r['to'] === '62855' && str_contains($r['text']['body'], '08.00'));
        $this->hook($this->pesan('mau bicara dengan admin', 'm2'));
        $this->assertFalse($c->refresh()->bot);
        $this->hook($this->pesan('halo?', 'm3'));
        $this->assertSame(2, $n, 'sesudah diambil alih, bot diam');
        $this->own('POST', "/api/chat/{$c->id}", ['text' => 'Ada yang bisa dibantu?'])->assertOk()->assertJsonPath('unread', 0);
        $this->assertSame(3, $n);
        $this->travel(25)->hours();
        $this->own('POST', "/api/chat/{$c->id}", ['text' => 'Masih di sana?'])->assertStatus(422);
        $this->assertSame(3, $n);
        // Instagram: gema pesan sendiri diabaikan.
        $this->hook(['object' => 'instagram', 'entry' => [['messaging' => [['sender' => ['id' => 'ig1'], 'timestamp' => now()->timestamp * 1000, 'message' => ['mid' => 'e1', 'text' => 'halo', 'is_echo' => true]]]]]]);
        $this->assertSame(1, Chat::count());
        // Percakapan uji tidak mengirim apa pun ke luar.
        $this->own('POST', '/api/chat/uji', ['text' => 'menu'])->assertOk()->assertJsonPath('messages.1.by', 'bot');
        $this->assertSame(3, $n);
    }

    public function test_katalog_untuk_media_sosial(): void
    {
        $this->siap(['store_open' => true]);
        $this->product(['name' => '=SUM(1)', 'price' => 15000, 'image' => '/gambar/x/a.jpg', 'track_stock' => false]);
        $this->product(['name' => 'Tanpa foto', 'price' => 15000]);
        $csv = $this->get("/toko/{$this->b->slug}/katalog.csv")->assertOk()->getContent();
        $rows = array_map(fn ($l) => str_getcsv($l, ',', '"', ''), explode("\n", trim($csv)));
        $this->assertCount(2, $rows);
        $this->assertSame(['id', 'title', 'description', 'availability', 'condition', 'price'], array_slice($rows[0], 0, 6));
        $this->assertSame(["'=SUM(1)", 'in stock', '15000 IDR'], [$rows[1][1], $rows[1][3], $rows[1][5]]);
        $this->assertStringContainsString("in_stock\t", $this->get("/toko/{$this->b->slug}/katalog.csv?untuk=google")->getContent());
    }

    // ------------------------------------------------------------------ AI

    private function claude(array $body, int $status = 200): object
    {
        $c = new class($body, $status) implements ClientInterface
        {
            public array $sent = [];

            public function __construct(public array $body, public int $status) {}

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->sent[] = [(string) $request->getUri(), json_decode((string) $request->getBody(), true), $request->getHeaderLine('Authorization').$request->getHeaderLine('x-api-key')];

                return new Response($this->status, ['Content-Type' => 'application/json'], json_encode($this->body));
            }
        };
        app()->instance('ai.transporter', $c);

        return $c;
    }

    public function test_saran_ai_hanya_mengirim_angka_gabungan(): void
    {
        $this->siap(['ai_provider' => 'anthropic', 'ai_daily' => 2], ['anthropic' => ['api_key' => 'sk-uji']]);
        $p = $this->product(['name' => 'Kopi', 'price' => 20000], 50, 8000);
        $c = Customer::create(['name' => 'Sangat Rahasia', 'phone' => '6281999']);
        $this->ok($this->op('sale.create', $this->sale([[$p, 3]], ['customer_id' => $c->id])));
        $j = $this->claude(['id' => 'm', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-6', 'stop_reason' => 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
            'content' => [['type' => 'thinking', 'thinking' => '', 'signature' => 'x'], ['type' => 'text', 'text' => json_encode(['saran' => [['judul' => 'Tambah stok kopi', 'alasan' => 'Terjual 3', 'langkah' => 'Beli lagi']]])]]]);
        $this->own('POST', '/api/ai/saran')->assertOk()->assertJsonPath('items.0.judul', 'Tambah stok kopi')->assertJsonPath('demo', false);
        [$url, $body, $key] = $j->sent[0];
        $this->assertStringContainsString('/v1/messages', $url);
        $this->assertSame('claude-opus-5-6', $body['model']);
        $this->assertStringEndsWith('sk-uji', $key);
        $this->assertArrayNotHasKey('thinking', $body);
        $kirim = json_encode($body);
        $this->assertStringContainsString('Kopi', $kirim);
        foreach (['Rahasia', '6281999', 'Pemilik\\"', $this->owner->email] as $x) {
            $this->assertStringNotContainsString($x, $kirim);
        }
        $this->own('POST', '/api/ai/saran')->assertOk();
        $this->assertCount(1, $j->sent, 'jawaban yang sama disimpan enam jam');
        $j->body['stop_reason'] = 'refusal';
        $j->body['content'] = [];
        $this->own('POST', '/api/ai/saran', ['question' => 'a'])->assertStatus(422);
        $this->own('POST', '/api/ai/saran', ['question' => 'b'])->assertStatus(429);
        $this->claude(['type' => 'error', 'error' => ['type' => 'authentication_error', 'message' => 'invalid x-api-key']], 401);
        $this->own('POST', '/api/sambungan/anthropic/tes')->assertStatus(502);
        $this->as($this->cashier)->postJson('/api/ai/saran')->assertStatus(403);
    }

    public function test_simulasi_hanya_di_usaha_contoh(): void
    {
        $this->siap([]);
        foreach (['ppob_provider', 'courier_provider', 'wa_provider', 'ai_provider'] as $k) {
            $this->own('POST', '/api/settings', ['settings' => [$k => 'demo']])->assertStatus(422);
        }
        // Dipaksa lewat database pun tidak jalan.
        $this->b->update(['settings' => ['ppob_provider' => 'demo', 'courier_provider' => 'demo', 'wa_provider' => 'demo', 'ai_provider' => 'demo']]);
        $p = $this->product(['price' => 12000, 'type' => 'ppob', 'track_stock' => false, 'ppob_sku' => 'x']);
        $this->rejected($this->op('sale.create', $this->sale([[$p, 1, ['meta' => ['customer_no' => '08123456']]]])), 'usaha contoh');
        $this->assertNull(Broadcasts::provider());
        $this->own('POST', '/api/ai/saran')->assertStatus(422);
        $this->assertFalse(\App\Services\Ai::ready());
    }
}
