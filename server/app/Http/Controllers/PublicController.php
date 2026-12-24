<?php

namespace App\Http\Controllers;

use App\Models\Booking;
use App\Models\Business;
use App\Models\DiningTable;
use App\Models\Feedback;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\PaymentIntent;
use App\Models\Product;
use App\Services\Payments\Intents;
use App\Services\PublicService;
use App\Support\Ctx;
use App\Support\Fail;
use App\Support\Phone;
use App\Support\Settings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Halaman untuk pelanggan: tanpa masuk, hanya lewat tautan acak atau nama toko. */
class PublicController
{
    private function store(string $slug, ?string $outlet = null): Outlet
    {
        $b = Business::where('slug', $slug)->first() ?? throw new Fail('Toko tidak ditemukan.', 404);
        Ctx::set($b);
        $q = Outlet::where('active', true)->where('type', 'toko')->orderBy('created_at');

        return ($outlet ? $q->find($outlet) : $q->first()) ?? throw new Fail('Toko tidak ditemukan.', 404);
    }

    private function table(string $token): array
    {
        $t = DiningTable::withoutGlobalScopes()->whereNull('deleted_at')->where('qr_token', $token)->first() ?? throw new Fail('Kode meja tidak dikenal.', 404);
        Ctx::set(Business::find($t->business_id));
        $o = Outlet::find($t->outlet_id);
        Settings::for($o)['table_order_open'] || throw new Fail('Pesan dari meja sedang ditutup. Silakan panggil pelayan.', 403);

        return [$t, $o];
    }

    private function orderBy(string $token): Order
    {
        $o = Order::withoutGlobalScopes()->whereNull('deleted_at')->where('token', $token)->first() ?? throw new Fail('Struk tidak ditemukan.', 404);
        Ctx::set(Business::find($o->business_id));

        return $o;
    }

    public function shop(Request $r, string $slug)
    {
        $o = $this->store($slug, $r->query('outlet'));
        $s = Settings::for($o);

        return PublicService::catalog($o, 'online') + ['open' => $s['store_open'], 'outlets' => Outlet::where('active', true)->where('type', 'toko')->get(['id', 'name', 'address'])];
    }

    public function shopOrder(Request $r, string $slug)
    {
        $d = $r->validate(['outlet_id' => 'nullable|uuid', 'items' => 'required|array|min:1|max:100', 'name' => 'required|string|max:60', 'phone' => 'required|string|max:30', 'address' => 'nullable|string|max:300', 'note' => 'nullable|string|max:300', 'pickup_at' => 'nullable|string|max:40', 'postal' => 'nullable|digits:5', 'courier' => 'nullable|string|max:80']);
        $o = $this->store($slug, $d['outlet_id'] ?? null);
        Settings::for($o)['store_open'] || throw new Fail('Toko online sedang tutup.', 403);
        $or = DB::transaction(fn () => PublicService::order($o, 'online', $d));

        return ['token' => $or->token, 'no' => $or->no, 'total' => $or->total];
    }

    /** Ongkir untuk isi keranjang. Beratnya dibaca dari katalog, bukan dari kiriman pembeli. */
    public function shopRates(Request $r, string $slug)
    {
        $d = $r->validate(['outlet_id' => 'nullable|uuid', 'postal' => 'required|digits:5', 'items' => 'required|array|min:1|max:100', 'items.*.product_id' => 'required|uuid', 'items.*.qty' => 'required|integer|between:1,999']);
        $o = $this->store($slug, $d['outlet_id'] ?? null);
        Settings::for($o)['store_open'] || throw new Fail('Toko online sedang tutup.', 403);
        $p = Product::where('active', true)->where('online', true)->whereIn('id', array_column($d['items'], 'product_id'))->get()->keyBy('id');

        return \App\Services\Courier::rates($o, $d['postal'], array_map(fn ($i) => ['product_id' => $i['product_id'], 'qty_m' => $i['qty'] * 1000, 'price' => $p[$i['product_id']]?->price ?? 0, 'name' => $p[$i['product_id']]?->name ?? throw new Fail('Ada barang yang sudah tidak tersedia.')], $d['items']));
    }

    public function tableMenu(string $token)
    {
        [$t, $o] = $this->table($token);
        $bill = Order::with('items')->where('table_id', $t->id)->where('status', 'buka')->where('kind', 'jual')->latest('opened_at')->first();

        return PublicService::catalog($o, 'dinein') + ['table' => $t->only(['name', 'area']), 'bill' => $bill ? ['total' => $bill->total, 'items' => $bill->items->where('voided', false)->map->only(['name', 'qty_m', 'kitchen'])->values()] : null];
    }

    public function tableOrder(Request $r, string $token)
    {
        $d = $r->validate(['items' => 'required|array|min:1|max:100', 'name' => 'nullable|string|max:60', 'phone' => 'nullable|string|max:30', 'note' => 'nullable|string|max:300']);
        [$t, $o] = $this->table($token);
        $or = DB::transaction(fn () => PublicService::order($o, 'dinein', $d, $t));

        return ['token' => $or->token, 'no' => $or->no, 'total' => $or->total];
    }

    public function receipt(string $token)
    {
        $o = $this->orderBy($token);

        return PublicService::receipt($o) + ['pay_online' => (bool) Settings::for()['payment_provider'] && $o->status === 'buka' && ! empty($o->meta['publik']), 'left' => max(0, $o->total - $o->paid)];
    }

    public function pay(string $token)
    {
        $o = $this->orderBy($token);
        ! empty($o->meta['publik']) || throw new Fail('Silakan bayar di kasir.', 403);
        $i = Intents::create($o, $o->total - $o->paid, 'qris');

        return $i->only(['id', 'amount', 'status', 'qr_string', 'url', 'provider']);
    }

    public function payStatus(string $token, string $id)
    {
        $o = $this->orderBy($token);
        $i = PaymentIntent::where('order_id', $o->id)->find($id) ?? throw new Fail('Tagihan tidak ditemukan.', 404);

        return Intents::refresh($i)->only(['id', 'amount', 'status']);
    }

    public function feedback(Request $r, string $token)
    {
        $d = $r->validate(['score' => 'required|integer|between:1,5', 'comment' => 'nullable|string|max:1000']);
        $o = $this->orderBy($token);
        $o->status === 'selesai' || throw new Fail('Ulasan bisa diisi setelah transaksi selesai.');
        Feedback::where('order_id', $o->id)->exists() && throw new Fail('Ulasan sudah diisi. Terima kasih.');
        Feedback::create(['order_id' => $o->id, 'outlet_id' => $o->outlet_id] + $d);

        return ['ok' => true];
    }

    public function bookingInfo(Request $r, string $slug)
    {
        $o = $this->store($slug, $r->query('outlet'));
        Settings::for($o)['booking_open'] || throw new Fail('Pemesanan online sedang ditutup.', 403);

        return ['business' => ['name' => Ctx::business()->name, 'type' => Ctx::business()->type], 'outlet' => $o->only(['id', 'name', 'address', 'phone']),
            'services' => Product::where('type', 'jasa')->where('active', true)->where('online', true)->where('has_variants', false)->orderBy('name')->get(['id', 'name', 'price', 'duration_min']),
            'staff' => \App\Models\User::where('active', true)->get(['id', 'name', 'outlet_ids', 'role_id'])->filter(fn ($u) => $u->allows_outlet($o->id) && Ctx::business()->type === 'jasa')->map->only(['id', 'name'])->values()];
    }

    public function book(Request $r, string $slug)
    {
        $d = $r->validate(['outlet_id' => 'nullable|uuid', 'name' => 'required|string|max:100', 'phone' => 'required|string|max:30', 'starts_at' => 'required|date|after:now', 'pax' => 'nullable|integer|min:1|max:100', 'product_id' => 'nullable|uuid', 'staff_id' => 'nullable|uuid', 'note' => 'nullable|string|max:250']);
        $o = $this->store($slug, $d['outlet_id'] ?? null);
        Settings::for($o)['booking_open'] || throw new Fail('Pemesanan online sedang ditutup.', 403);
        $p = ! empty($d['product_id']) ? Product::where('type', 'jasa')->find($d['product_id']) : null;
        $staff = ! empty($d['staff_id']) ? \App\Models\User::where('active', true)->find($d['staff_id']) : null;
        $b = DB::transaction(function () use ($d, $o, $p, $staff) {
            $at = \Carbon\CarbonImmutable::parse($d['starts_at'])->utc();
            $m = new Booking(['outlet_id' => $o->id, 'kind' => $p ? 'janji' : 'meja', 'name' => $d['name'], 'phone' => Phone::norm($d['phone']), 'pax' => $d['pax'] ?? 1, 'product_id' => $p?->id, 'staff_id' => $staff?->id, 'starts_at' => $at,
                'ends_at' => $at->addMinutes($p && $p->duration_min ? $p->duration_min : 120), 'note' => $d['note'] ?? null, 'source' => 'online', 'token' => Str::random(24), 'status' => 'baru']);
            // Kunci outlet supaya dua orang tidak mendapat waktu yang sama pada saat bersamaan.
            Outlet::whereKey($o->id)->lockForUpdate()->first();
            ResourceController::clash($m, []);
            $m->save();

            return $m;
        });
        \App\Support\Audit::log('pesan_online', "Pemesanan online dari {$b->name}", ['outlet_id' => $o->id, 'subject_type' => 'booking', 'subject_id' => $b->id]);

        return ['token' => $b->token, 'status' => $b->status];
    }

    /** Mesin pesan sendiri di dalam toko: memakai token perangkat, bayar di kasir atau lewat QRIS. */
    public function kiosk()
    {
        return PublicService::catalog(Outlet::find(Ctx::$device->outlet_id), 'kiosk');
    }

    public function kioskOrder(Request $r)
    {
        $d = $r->validate(['items' => 'required|array|min:1|max:100', 'name' => 'nullable|string|max:60', 'phone' => 'nullable|string|max:30', 'note' => 'nullable|string|max:300']);
        $o = Outlet::find(Ctx::$device->outlet_id);
        $or = DB::transaction(fn () => PublicService::order($o, 'kiosk', $d));

        return ['token' => $or->token, 'no' => $or->no, 'total' => $or->total, 'queue_no' => $or->queue_no];
    }
}
