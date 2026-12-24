<?php

namespace App\Http\Controllers;

use App\Models\Broadcast;
use App\Models\BroadcastItem;
use App\Models\Business;
use App\Models\Chat;
use App\Models\ChatMessage;
use App\Models\Customer;
use App\Models\Order;
use App\Models\PpobTx;
use App\Models\Product;
use App\Models\Shipment;
use App\Services\Ai;
use App\Services\Broadcasts;
use App\Services\Chats;
use App\Services\Courier;
use App\Services\Digiflazz;
use App\Services\Meta;
use App\Services\Ppob;
use App\Support\Audit;
use App\Support\Ctx;
use App\Support\Fail;
use App\Support\Perm;
use App\Support\Settings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/** Layanan luar: PPOB, kurir, pesan pelanggan, promosi, dan AI. Tidak dibungkus transaksi karena memanggil penyedia. */
class LinkController
{
    // ------------------------------------------------------------------ PPOB

    public function ppobInquiry(Request $r)
    {
        $d = $r->validate(['product_id' => 'required|uuid', 'customer_no' => 'required|string|max:60']);

        return Ppob::inquiry(Product::findOrFail($d['product_id']), $d['customer_no']);
    }

    /** Jalankan atau tanyakan pembelian PPOB dari satu penjualan. */
    public function ppobRun(string $order)
    {
        $rows = PpobTx::where('outlet_id', Ctx::$device->outlet_id)->where('order_id', $order)->get();

        return $rows->map(fn ($t) => Ppob::run($t)->only(['id', 'order_item_id', 'customer_no', 'status', 'sn', 'message']))->values();
    }

    public function ppobProducts(Request $r)
    {
        Perm::need('produk.ubah');
        $s = Settings::for();
        if ($s['ppob_provider'] === 'demo' && Ctx::business()->is_demo) {
            return [['sku' => 'demo5', 'name' => 'Pulsa contoh 5.000', 'category' => 'Pulsa', 'brand' => 'CONTOH', 'price' => 5400, 'active' => true], ['sku' => 'plndemo20', 'name' => 'Token listrik contoh 20.000', 'category' => 'PLN', 'brand' => 'PLN', 'price' => 20100, 'active' => true]];
        }

        return (new Digiflazz)->products($r->query('kind') === 'pascabayar' ? 'pascabayar' : 'prabayar');
    }

    public function ppobList(Request $r)
    {
        Perm::need('laporan', 'kasir.jual');

        return PpobTx::whereIn('outlet_id', Ctx::$user->outlets())->latest()->limit(200)->get()->makeHidden(Ctx::$user->can_do('produk.modal') ? [] : ['cost']);
    }

    // ------------------------------------------------------------------ kurir

    private static function order(string $id): Order
    {
        $o = Order::with('items')->findOrFail($id);
        Perm::outlet($o->outlet_id);

        return $o;
    }

    public function shipments(string $order)
    {
        Perm::need('kasir.jual', 'laporan');
        self::order($order);

        return Shipment::where('order_id', $order)->latest()->get()->map(fn ($s) => Courier::view(Courier::refresh($s)));
    }

    public function shipRates(Request $r, string $order)
    {
        Perm::need('kasir.jual');
        $o = self::order($order);

        return Courier::rates(\App\Models\Outlet::find($o->outlet_id), (string) $r->input('postal'), $o->items->where('voided', false)->map(fn ($i) => $i->only(['product_id', 'qty_m', 'price', 'name']))->values()->all());
    }

    public function ship(Request $r, string $order)
    {
        Perm::need('kasir.jual');
        $o = self::order($order);
        if ($r->filled('waybill')) {
            $d = $r->validate(['waybill' => 'required|string|max:60', 'manual' => 'required|string|max:40']);

            return Courier::view(Courier::manual($o, $d['manual'], $d['waybill']));
        }
        $d = $r->validate(['courier' => 'required|string|max:80', 'postal' => 'required|digits:5', 'name' => 'required|string|max:80', 'phone' => 'required|string|max:30', 'address' => 'required|string|min:10|max:300', 'note' => 'nullable|string|max:100', 'confirm' => 'accepted']);

        return Cache::lock('kirim|'.$o->id, 60)->get(fn () => Courier::view(Courier::create($o, $d))) ?: throw new Fail('Kurir untuk pesanan ini sedang dipesan.');
    }

    public function shipCancel(Request $r, string $id)
    {
        Perm::need('kasir.jual');
        $s = Shipment::findOrFail($id);
        Perm::outlet($s->outlet_id);

        return Courier::view(Courier::cancel($s, mb_substr((string) $r->input('reason'), 0, 100)));
    }

    // ------------------------------------------------------------------ promosi

    public function templates()
    {
        Perm::need('promo.ubah');

        return Broadcasts::templates();
    }

    public function audience(Request $r)
    {
        Perm::need('promo.ubah');
        $n = Broadcasts::audience((array) $r->input('audience', []))->distinct()->count('phone');

        return ['count' => $n, 'cost' => $n * Settings::for()['wa_price'], 'consented' => Customer::where('consent_marketing', true)->whereNotNull('phone')->count(), 'customers' => Customer::whereNotNull('phone')->count()];
    }

    public function broadcasts()
    {
        Perm::need('promo.ubah');
        Broadcasts::provider() === 'demo' && Broadcasts::tick(200); // usaha contoh tidak menunggu penjadwal

        return Broadcast::latest()->limit(50)->get()->map(fn ($b) => Broadcasts::view($b));
    }

    public function broadcast(Request $r)
    {
        Perm::need('promo.ubah');
        $d = $r->validate(['name' => 'required|string|max:80', 'template' => 'required|string|max:200', 'language' => 'required|string|max:10', 'params' => 'nullable|array|max:20', 'audience' => 'nullable|array', 'start_at' => 'nullable|date|after:-1 hour|before:+60 days', 'confirm' => 'accepted']);

        return Broadcasts::view(Broadcasts::create($d));
    }

    public function broadcastAct(string $id, string $act)
    {
        Perm::need('promo.ubah');
        $b = Broadcast::findOrFail($id);
        $to = ['jeda' => 'jeda', 'lanjut' => 'jalan', 'batal' => 'batal'][$act] ?? throw new Fail('Tidak dikenal.', 404);
        in_array($b->status, ['jalan', 'jeda'], true) || throw new Fail('Promosi ini sudah selesai.');
        $b->update(['status' => $to] + ($to === 'jalan' ? ['note' => null] : []));
        $to === 'batal' && BroadcastItem::where('broadcast_id', $b->id)->where('status', 'antre')->update(['status' => 'lewati', 'error' => 'Dibatalkan']);
        Audit::log('promosi', "Promosi {$b->name}: $act", ['subject_type' => 'broadcast', 'subject_id' => $b->id]);

        return Broadcasts::view($b);
    }

    public function broadcastItems(string $id)
    {
        Perm::need('promo.ubah');
        $n = Customer::withTrashed()->pluck('name', 'id');

        return BroadcastItem::where('broadcast_id', $id)->latest('updated_at')->limit(500)->get()->map(fn ($i) => $i->only(['id', 'phone', 'status', 'error']) + ['name' => $n[$i->customer_id] ?? '-']);
    }

    private static function stopper(string $token): Customer
    {
        $id = explode('.', $token)[0];
        $c = \Illuminate\Support\Str::isUuid($id) ? Customer::withoutGlobalScopes()->whereNull('deleted_at')->find($id) : null;
        if (! $c || ! hash_equals(Broadcasts::stopToken($c), $token)) {
            throw new Fail('Tautan ini tidak berlaku.', 404);
        }
        Ctx::set(Business::find($c->business_id));

        return $c;
    }

    public function stopInfo(string $token)
    {
        $c = self::stopper($token);

        return ['business' => Ctx::business()->name, 'on' => $c->consent_marketing];
    }

    public function stop(string $token)
    {
        Broadcasts::optOut(self::stopper($token), 'tautan berhenti');

        return ['ok' => true];
    }

    // ------------------------------------------------------------------ percakapan

    public function chats()
    {
        Perm::need('pelanggan.lihat');

        return Chat::orderByDesc('last_at')->limit(200)->get();
    }

    public function chat(string $id)
    {
        Perm::need('pelanggan.lihat');
        $c = Chat::findOrFail($id);
        $c->unread && $c->update(['unread' => 0]);
        $n = \App\Models\User::withTrashed()->pluck('name', 'id');

        return $c->toArray() + ['open' => $c->channel === 'uji' || (bool) $c->window_until?->isFuture(), 'messages' => ChatMessage::where('chat_id', $id)->latest()->orderByDesc('id')->limit(200)->get()->reverse()->values()->map(fn ($m) => $m->only(['id', 'by', 'text', 'status', 'error']) + ['at' => $m->created_at->toIso8601ZuluString(), 'name' => $n[$m->user_id] ?? null])];
    }

    public function chatSend(Request $r, string $id)
    {
        Perm::need('pelanggan.ubah');
        $d = $r->validate(['text' => 'required|string|max:1900']);
        Chats::reply(Chat::findOrFail($id), $d['text'], 'orang');

        return $this->chat($id);
    }

    public function chatBot(Request $r, string $id)
    {
        Perm::need('pelanggan.ubah');
        Chat::findOrFail($id)->update(['bot' => $r->boolean('bot')]);

        return $this->chat($id);
    }

    /** Coba jawaban otomatis tanpa akun Meta. Pesannya tidak dikirim ke mana pun. */
    public function chatTry(Request $r)
    {
        Perm::need('pelanggan.ubah');
        $d = $r->validate(['text' => 'required|string|max:1000']);
        $c = Chats::inbound('uji', 'uji-'.Ctx::$user->id, $d['text'], null, 'Percakapan uji');

        return $this->chat($c->id);
    }

    // ------------------------------------------------------------------ AI

    public function insight(Request $r)
    {
        Perm::need('laporan');
        $d = $r->validate(['question' => 'nullable|string|max:500', 'outlet' => 'nullable|uuid']);
        Ai::ready() || throw new Fail('Saran AI belum disambungkan. Isi kunci API Anthropic di Pengaturan, Saran AI.');
        $today = \Carbon\CarbonImmutable::parse(Settings::today());
        $f = ['from' => $today->subDays(29)->toDateString(), 'to' => $today->toDateString(), 'outlets' => ! empty($d['outlet']) ? [Perm::outlet($d['outlet'])->id] : Ctx::$user->outlets()];
        $key = 'saran|'.md5(json_encode([Ctx::id(), $f, $d['question'] ?? '', Ctx::$user->can_do('produk.modal')]));

        return Cache::remember($key, 21600, fn () => Ai::insight($f, trim($d['question'] ?? '')) + ['at' => now()->toIso8601ZuluString(), 'from' => $f['from'], 'to' => $f['to']]);
    }

    // ------------------------------------------------------------------ uji sambungan

    /** Hanya membaca: tidak membeli, mengirim, atau memesan apa pun. */
    public function test(string $what)
    {
        Perm::need('pengaturan');
        $sec = Ctx::business()->secrets ?? [];
        try {
            return ['message' => match ($what) {
                'digiflazz' => 'Tersambung. Saldo Digiflazz '.Audit::rp((new Digiflazz)->balance()),
                'whatsapp' => 'Tersambung. '.count(Meta::templates()).' template promosi disetujui.',
                'biteship' => Http::withHeaders(['Authorization' => $sec['biteship']['api_key'] ?? throw new Fail('Kunci belum diisi.')])->acceptJson()->timeout(20)->get('https://api.biteship.com/v1/couriers')->throw(fn () => throw new Fail('Biteship menolak kunci ini.')) ? 'Tersambung ke Biteship.' : '',
                'anthropic' => (function () use ($sec) {
                    $o = app()->bound('ai.transporter') ? ['transporter' => app('ai.transporter')] : ['timeout' => 20.0];
                    (new \Anthropic\Client(apiKey: $sec['anthropic']['api_key'] ?? throw new Fail('Kunci belum diisi.'), requestOptions: $o))->models->retrieve(Settings::for()['ai_model']);

                    return 'Tersambung. Model siap dipakai.';
                })(),
                default => throw new Fail('Tidak dikenal.', 404),
            }];
        } catch (\Illuminate\Http\Client\ConnectionException|\Anthropic\Core\Exceptions\APIConnectionException) {
            throw new Fail('Layanan itu tidak bisa dihubungi dari server ini.', 502);
        } catch (\Anthropic\Core\Exceptions\APIStatusException) {
            throw new Fail('Kunci API Anthropic ditolak.', 502);
        }
    }

    // ------------------------------------------------------------------ webhook

    private static function biz(string $id): Business
    {
        return Business::find($id) ?? throw new Fail('Tidak dikenal.', 404);
    }

    public function metaVerify(Request $r, string $business)
    {
        self::biz($business);
        // PHP mengubah titik di "hub.mode" menjadi garis bawah.
        if ($r->query('hub_mode') !== 'subscribe' || ! hash_equals(Meta::verifyToken($business), (string) $r->query('hub_verify_token'))) {
            return response('ditolak', 403);
        }

        return response((string) $r->query('hub_challenge'), 200, ['Content-Type' => 'text/plain']);
    }

    public function metaHook(Request $r, string $business)
    {
        $b = self::biz($business);
        $sig = (string) $r->header('X-Hub-Signature-256');
        $ok = false;
        foreach (['whatsapp', 'instagram', 'messenger'] as $p) {
            $s = $b->secrets[$p]['app_secret'] ?? '';
            $ok = $ok || ($s !== '' && hash_equals('sha256='.hash_hmac('sha256', $r->getContent(), $s), $sig));
        }
        if (! $ok) {
            return response()->json(['message' => 'tanda tangan salah'], 403);
        }
        $ev = Chats::parse($r->json()->all());
        // Dijawab dulu, dikerjakan sesudahnya: Meta mengulang kiriman yang lambat dijawab.
        dispatch(fn () => Ctx::as(Business::find($business), fn () => Chats::handle($ev)))->afterResponse();

        return ['ok' => true];
    }

    public function digiflazzHook(Request $r, string $business)
    {
        $b = self::biz($business);
        $s = $b->secrets['digiflazz']['webhook_secret'] ?? '';
        if ($s === '' || ! hash_equals('sha1='.hash_hmac('sha1', $r->getContent(), $s), (string) $r->header('X-Hub-Signature'))) {
            return response()->json(['message' => 'tanda tangan salah'], 403);
        }
        $d = (array) $r->json('data', []);
        Ctx::as($b, function () use ($d) {
            $t = PpobTx::where('ref_id', (string) ($d['ref_id'] ?? ''))->where('provider', 'digiflazz')->first();
            // Ping atau pembelian dari luar aplikasi ini diabaikan.
            $t && $t->status === 'menunggu' && $t->customer_no === (string) ($d['customer_no'] ?? $t->customer_no) && Ppob::settle($t, Digiflazz::norm($d));
        });

        return ['ok' => true];
    }

    public function biteshipHook(Request $r, string $business)
    {
        $b = self::biz($business);
        $s = $b->secrets['biteship']['webhook_secret'] ?? '';
        if ($r->getContent() === '' || $r->json()->all() === []) {
            return ['ok' => true]; // uji pemasangan dari dasbor Biteship
        }
        if ($s === '' || ! hash_equals($s, (string) $r->header('X-Kasir-Kunci'))) {
            return response()->json(['message' => 'kunci salah'], 403);
        }
        Ctx::as($b, function () use ($r) {
            $sh = Shipment::where('provider', 'biteship')->where('external_id', (string) $r->json('order_id'))->first();
            $sh && Courier::absorb($sh, $r->json()->all());
        });

        return ['ok' => true];
    }

    // ------------------------------------------------------------------ katalog untuk iklan dan toko di media sosial

    public function feed(Request $r, string $slug)
    {
        $b = Business::where('slug', $slug)->firstOrFail();
        Ctx::set($b);
        $o = \App\Models\Outlet::where('active', true)->where('type', 'toko')->orderBy('created_at')->firstOrFail();
        abort_unless(Settings::for($o)['store_open'], 404);
        $for = $r->query('untuk', 'meta');
        $cat = \App\Services\PublicService::catalog($o, 'online');
        $names = collect($cat['categories'])->pluck('name', 'id');
        $id = $for === 'tiktok' ? 'sku_id' : 'id';
        $head = [$id, 'title', 'description', 'availability', 'condition', 'price', 'link', 'image_link', 'brand', 'product_type'];
        $sep = $for === 'google' ? "\t" : ',';
        $f = fopen('php://temp', 'r+');
        fputcsv($f, $head, $sep, '"', '');
        foreach ($cat['products'] as $p) {
            if ($p['has_variants'] || ! $p['image'] || $p['price'] <= 0) {
                continue; // platform menolak barang tanpa foto atau harga
            }
            $t = $p['name'].($p['variant_name'] ? " {$p['variant_name']}" : '');
            $av = $p['sold_out'] ? 'out of stock' : 'in stock';
            // Tanda kutip tunggal mencegah aplikasi lembar kerja membaca nama barang sebagai rumus.
            $safe = fn ($x) => preg_match('/^[=+\-@\t\r]/', $x) ? "'$x" : $x;
            fputcsv($f, [$p['id'], $safe(mb_substr($t, 0, 150)), $safe(mb_substr($p['description'] ?: $t, 0, 5000)), $for === 'google' ? str_replace(' ', '_', $av) : $av, 'new', $p['price'].' IDR', url("/toko/$slug?p={$p['id']}"), url($p['image']), $safe(mb_substr($b->name, 0, 70)), $safe($names[$p['category_id']] ?? '')], $sep, '"', '');
        }
        rewind($f);

        return response(stream_get_contents($f), 200, ['Content-Type' => ($for === 'google' ? 'text/tab-separated-values' : 'text/csv').'; charset=utf-8', 'Cache-Control' => 'public, max-age=900']);
    }
}
