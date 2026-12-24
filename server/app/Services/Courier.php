<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\Shipment;
use App\Support\Audit;
use App\Support\Ctx;
use App\Support\Fail;
use App\Support\Settings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/** Ongkir, pesan kurir, dan lacak resi lewat Biteship (biteship.com/id/docs). */
class Courier
{
    public const STATUS = ['confirmed' => 'dipesan', 'scheduled' => 'dijadwalkan', 'allocated' => 'kurir ditugaskan', 'picking_up' => 'kurir menjemput', 'picked' => 'sudah dijemput', 'in_transit' => 'dalam perjalanan', 'dropping_off' => 'diantar', 'delivered' => 'sampai',
        'on_hold' => 'tertahan', 'return_in_transit' => 'dikembalikan', 'returned' => 'kembali ke toko', 'rejected' => 'ditolak', 'disposed' => 'dimusnahkan', 'cancelled' => 'dibatalkan', 'courier_not_found' => 'kurir tidak ada'];

    public static function provider(array $s): ?string
    {
        $p = $s['courier_provider'];
        if ($p === 'demo' && ! Ctx::business()->is_demo) {
            return null;
        }

        return $p;
    }

    private static function api(): \Illuminate\Http\Client\PendingRequest
    {
        $k = Ctx::business()->secrets['biteship']['api_key'] ?? null;

        return Http::baseUrl('https://api.biteship.com/v1')->withHeaders(['Authorization' => $k ?: throw new Fail('Isi API key Biteship dulu di Pengaturan.')])->acceptJson()->timeout(25);
    }

    private static function read(\Illuminate\Http\Client\Response $r): array
    {
        $j = $r->json() ?? [];
        if ($r->failed() || ($j['success'] ?? true) === false) {
            throw new Fail('Biteship: '.mb_substr((string) ($j['error'] ?? 'permintaan ditolak, kode '.$r->status()), 0, 200), 502);
        }

        return $j;
    }

    /** @param array<int,array{product_id:string,qty_m:int,price:int,name:string}> $lines */
    private static function items(array $lines, int $default): array
    {
        $p = Product::withTrashed()->whereIn('id', array_filter(array_column($lines, 'product_id')))->get()->keyBy('id');

        return array_map(function ($l) use ($p, $default) {
            $x = $p[$l['product_id'] ?? ''] ?? null;
            $n = max(1, (int) ceil($l['qty_m'] / 1000));
            $w = $x?->by_weight ? (int) ceil($l['qty_m'] / $n * (in_array(strtolower($x->unit), ['g', 'gr', 'gram'], true) ? 0.001 : 1)) : ($x?->weight_g ?: $default);

            return ['name' => mb_substr($l['name'], 0, 100), 'value' => (int) $l['price'], 'quantity' => $n, 'weight' => max(1, $w)];
        }, $lines);
    }

    /** Harga dihitung server dan disimpan sebentar, jadi pembeli tidak bisa mengirim ongkir karangannya sendiri. */
    public static function rates(Outlet $o, string $postal, array $lines): array
    {
        $s = Settings::for($o);
        $prov = self::provider($s) ?? throw new Fail('Pengiriman lewat kurir belum dibuka.');
        preg_match('/^\d{5}$/', $postal) || throw new Fail('Isi kode pos tujuan (5 angka).');
        $items = self::items($lines, max(1, $s['courier_default_g']));
        $g = array_sum(array_map(fn ($i) => $i['weight'] * $i['quantity'], $items));
        if ($prov === 'demo') {
            $kg = max(1, (int) ceil($g / 1000));

            return [['id' => 'simulasi:hemat', 'name' => 'Simulasi Hemat', 'price' => 9000 * $kg, 'duration' => '3 sampai 5 hari'], ['id' => 'simulasi:kilat', 'name' => 'Simulasi Kilat', 'price' => 16000 * $kg, 'duration' => '1 sampai 2 hari']];
        }
        preg_match('/^\d{5}$/', (string) $s['courier_postal']) || throw new Fail('Kode pos asal toko belum diisi di Pengaturan.');

        return Cache::remember('ongkir|'.Ctx::id().'|'.md5(json_encode([$s['courier_postal'], $postal, $s['courier_list'], $items])), 1800, function () use ($s, $postal, $items) {
            $r = self::read(self::api()->post('/rates/couriers', ['origin_postal_code' => (int) $s['courier_postal'], 'destination_postal_code' => (int) $postal, 'couriers' => preg_replace('/[^a-z0-9_,]/', '', strtolower($s['courier_list'])), 'items' => $items]));
            $out = array_map(fn ($x) => ['id' => $x['courier_code'].':'.$x['courier_service_code'], 'name' => trim(($x['courier_name'] ?? $x['company']).' '.($x['courier_service_name'] ?? $x['type'])), 'price' => (int) $x['price'], 'duration' => (string) ($x['duration'] ?? '')],
                array_filter($r['pricing'] ?? [], fn ($x) => (int) ($x['price'] ?? 0) > 0 && ! empty($x['courier_code']) && ! empty($x['courier_service_code'])));
            usort($out, fn ($a, $b) => $a['price'] <=> $b['price']);

            return array_slice($out, 0, 20) ?: throw new Fail('Tidak ada kurir yang melayani tujuan ini.');
        });
    }

    public static function pick(Outlet $o, string $postal, array $lines, string $id): array
    {
        return collect(self::rates($o, $postal, $lines))->firstWhere('id', $id) ?? throw new Fail('Pilihan kurir berubah. Pilih lagi.');
    }

    /** Pesan kurir sungguhan memotong saldo Biteship, jadi hanya dipanggil dari tombol yang ditekan pegawai. */
    public static function create(Order $o, array $d): Shipment
    {
        $out = Outlet::find($o->outlet_id);
        $s = Settings::for($out);
        $prov = self::provider($s) ?? throw new Fail('Kurir belum disambungkan.');
        in_array($o->status, ['buka', 'selesai'], true) || throw new Fail('Pesanan ini sudah dibatalkan.');
        $live = Shipment::where('order_id', $o->id)->whereNotIn('status', ['cancelled', 'rejected', 'courier_not_found', 'gagal'])->first();
        if ($live) {
            throw new Fail("Pesanan ini sudah punya kiriman {$live->courier}. Batalkan dulu bila ingin mengganti.");
        }
        $lines = $o->items->where('voided', false)->map(fn ($i) => $i->only(['product_id', 'qty_m', 'price', 'name']))->values()->all();
        $rate = self::pick($out, $d['postal'], $lines, $d['courier']);
        [$c, $t] = explode(':', $d['courier'], 2);
        $n = Shipment::where('order_id', $o->id)->count() + 1;
        // Percobaan yang putus di tengah jalan diulang dengan nomor rujukan yang sama, supaya kurir tidak terpesan dua kali.
        $sh = Shipment::where('order_id', $o->id)->where('provider', $prov)->where('status', 'gagal')->whereNull('external_id')->first()
            ?? new Shipment(['outlet_id' => $o->outlet_id, 'order_id' => $o->id, 'provider' => $prov, 'reference' => $o->no.'-'.substr(str_replace('-', '', $o->id), -6)."-$n"]);
        $sh->fill(['courier' => $c, 'service' => $t, 'status' => 'gagal', 'price' => $rate['price'],
            'data' => ['nama' => $d['name'], 'telepon' => $d['phone'], 'alamat' => $d['address'], 'kodepos' => $d['postal'], 'kurir' => $rate['name']]])->save();
        if ($prov === 'demo') {
            $sh->update(['external_id' => 'demo-'.$sh->id, 'status' => 'confirmed', 'waybill' => 'SIMULASI'.strtoupper(substr(str_replace('-', '', $sh->id), -8))]);
        } else {
            $s['courier_phone'] || throw new Fail('Nomor telepon penjemputan belum diisi di Pengaturan.');
            $r = self::api()->post('/orders', ['origin_contact_name' => $out->name, 'origin_contact_phone' => $s['courier_phone'], 'origin_address' => $out->address ?: throw new Fail('Alamat outlet belum diisi.'), 'origin_postal_code' => (int) $s['courier_postal'],
                'destination_contact_name' => $d['name'], 'destination_contact_phone' => $d['phone'], 'destination_address' => $d['address'], 'destination_postal_code' => (int) $d['postal'], 'destination_note' => $d['note'] ?? null,
                'courier_company' => $c, 'courier_type' => $t, 'delivery_type' => 'now', 'reference_id' => $sh->reference, 'items' => self::items($lines, max(1, $s['courier_default_g']))]);
            $j = $r->json() ?? [];
            // Nomor rujukan yang sama berarti pesanan ini sudah pernah dibuat; ambil yang sudah ada.
            if (($j['code'] ?? 0) == 40002060 && ! empty($j['details']['order_id'])) {
                $j = self::read(self::api()->get('/orders/'.rawurlencode($j['details']['order_id'])));
            } else {
                self::read($r);
            }
            self::absorb($sh, $j);
        }
        Audit::log('kiriman', "Kurir {$rate['name']} dipesan untuk {$o->no}, ".Audit::rp($sh->price), ['outlet_id' => $o->outlet_id, 'subject_type' => 'order', 'subject_id' => $o->id]);

        return $sh;
    }

    /** Resi dari kurir yang dipesan sendiri di luar aplikasi. */
    public static function manual(Order $o, string $courier, string $waybill): Shipment
    {
        return Shipment::create(['outlet_id' => $o->outlet_id, 'order_id' => $o->id, 'provider' => 'manual', 'reference' => 'M-'.$o->id.'-'.(Shipment::where('order_id', $o->id)->count() + 1), 'courier' => $courier, 'service' => '', 'status' => 'in_transit', 'waybill' => $waybill]);
    }

    public static function absorb(Shipment $sh, array $j): void
    {
        $st = strtolower(preg_replace('/([a-z])([A-Z])/', '$1_$2', (string) ($j['status'] ?? $j['order_status'] ?? '')));
        $price = (int) ($j['price'] ?? $j['order_price'] ?? 0);
        $sh->update(array_filter(['external_id' => $j['id'] ?? $j['order_id'] ?? null, 'status' => isset(self::STATUS[$st]) ? $st : null, 'waybill' => $j['courier']['waybill_id'] ?? $j['courier_waybill_id'] ?? null,
            'link' => ($l = $j['courier']['link'] ?? $j['courier_link'] ?? null) && str_starts_with((string) $l, 'https://') ? mb_substr($l, 0, 400) : null, 'price' => $price ?: null]));
    }

    public static function refresh(Shipment $sh): Shipment
    {
        if ($sh->provider === 'biteship' && $sh->external_id && ! in_array($sh->status, ['delivered', 'cancelled', 'returned', 'rejected', 'disposed'], true) && Cache::add('lacak|'.$sh->id, 1, 120)) {
            try {
                self::absorb($sh, self::read(self::api()->get('/orders/'.rawurlencode($sh->external_id))));
            } catch (Fail|\Illuminate\Http\Client\ConnectionException) {
                // Status terakhir tetap ditampilkan.
            }
        }

        return $sh;
    }

    public static function cancel(Shipment $sh, string $why): Shipment
    {
        if ($sh->provider === 'biteship' && $sh->external_id) {
            self::read(self::api()->post('/orders/'.rawurlencode($sh->external_id).'/cancel', ['cancellation_reason_code' => 'others', 'cancellation_reason' => $why ?: 'Dibatalkan toko']));
        }
        $sh->update(['status' => 'cancelled']);
        Audit::log('kiriman', "Kiriman {$sh->courier} {$sh->waybill} dibatalkan", ['outlet_id' => $sh->outlet_id, 'subject_type' => 'order', 'subject_id' => $sh->order_id, 'warn' => true]);

        return $sh;
    }

    public static function view(Shipment $s): array
    {
        return $s->only(['id', 'order_id', 'provider', 'courier', 'service', 'status', 'waybill', 'link', 'price']) + ['label' => self::STATUS[$s->status] ?? $s->status, 'name' => $s->data['kurir'] ?? trim($s->courier.' '.$s->service), 'created_at' => $s->created_at->toIso8601ZuluString()];
    }
}
