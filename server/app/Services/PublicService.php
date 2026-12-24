<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\DiningTable;
use App\Models\ModifierGroup;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\PriceLevel;
use App\Models\Product;
use App\Models\Promo;
use App\Models\Stock;
use App\Models\User;
use App\Support\Audit;
use App\Support\Counter;
use App\Support\Ctx;
use App\Support\Fail;
use App\Support\Phone;
use App\Support\Settings;
use Illuminate\Support\Str;

/** Pesanan dari pelanggan: QR meja, kiosk, dan toko online. Harga selalu dihitung server dari katalog. */
class PublicService
{
    public static function catalog(Outlet $o, string $channel): array
    {
        $s = Settings::for($o);
        $level = PriceLevel::where('channel', $channel)->value('id');
        $stock = Stock::where('outlet_id', $o->id)->pluck('qty_m', 'product_id');
        $now = now()->setTimezone($s['timezone']);
        $rows = Product::where('active', true)->where('online', true)->whereNotIn('type', ['bahan', 'ppob'])->orderBy('name')->get()
            ->filter(fn ($p) => self::sellable($p, $o, $now))
            ->map(fn ($p) => ['id' => $p->id, 'parent_id' => $p->parent_id, 'name' => $p->name, 'variant_name' => $p->variant_name, 'category_id' => $p->category_id, 'has_variants' => $p->has_variants,
                'price' => Promos::price($p->toArray(), $o->id, $level, 1000), 'unit' => $p->unit, 'image' => $p->image, 'description' => $p->description, 'allergens' => $p->allergens,
                'modifier_group_ids' => $p->modifier_group_ids ?? [], 'sold_out' => in_array($o->id, $p->off_outlets ?? [], true) || ($p->track_stock && ! $p->has_variants && ($stock[$p->id] ?? 0) <= 0 && ! $s['allow_negative'])])->values();

        return [
            'business' => ['name' => Ctx::business()->name, 'type' => Ctx::business()->type], 'outlet' => ['id' => $o->id, 'name' => $o->name, 'address' => $o->address, 'phone' => $o->phone],
            'settings' => array_intersect_key($s, array_flip(['tax_name', 'tax_bp', 'tax_inclusive', 'service_bp', 'service_base', 'service_channels', 'store_note', 'store_delivery_fee', 'booking_open', 'bank_info'])),
            'courier' => Courier::provider($s) !== null,
            'pay_online' => (bool) $s['payment_provider'],
            'categories' => \App\Models\Category::orderBy('sort')->orderBy('name')->get(['id', 'name', 'color']),
            'products' => $rows,
            'modifier_groups' => ModifierGroup::all()->map(fn ($g) => ['id' => $g->id, 'name' => $g->name, 'min_select' => $g->min_select, 'max_select' => $g->max_select,
                'options' => array_map(fn ($x) => ['id' => $x['id'], 'name' => $x['name'], 'price' => (int) $x['price']], $g->options ?? [])]),
        ];
    }

    private static function sellable(Product $p, Outlet $o, $now): bool
    {
        if ($sc = $p->schedule) {
            $t = $now->format('H:i');
            if (! empty($sc['days']) && ! in_array($now->dayOfWeek, array_map('intval', $sc['days']), true)) {
                return false;
            }
            if (! empty($sc['from']) && ! empty($sc['to']) && ($t < $sc['from'] || $t >= $sc['to'])) {
                return false;
            }
        }

        return true;
    }

    /** @param array $d {items:[{product_id,qty,modifier_ids,note}], name, phone, address, note, pickup_at, customer_ref} */
    public static function order(Outlet $o, string $channel, array $d, ?DiningTable $table = null): Order
    {
        $s = Settings::for($o);
        $level = PriceLevel::where('channel', $channel)->value('id');
        $now = now()->setTimezone($s['timezone']);
        $in = array_slice($d['items'] ?? [], 0, 100);
        $in || throw new Fail('Keranjang masih kosong.');
        $prods = Product::where('active', true)->where('online', true)->whereIn('id', array_column($in, 'product_id'))->get()->keyBy('id');
        $groups = ModifierGroup::all()->keyBy('id');
        $qtyBy = [];
        foreach ($in as $l) {
            $qtyBy[$l['product_id'] ?? ''] = ($qtyBy[$l['product_id'] ?? ''] ?? 0) + max(1, min(999, (int) ($l['qty'] ?? 1))) * 1000;
        }
        $lines = [];
        foreach ($in as $i => $l) {
            $p = $prods[$l['product_id'] ?? ''] ?? throw new Fail('Ada menu yang sudah tidak tersedia. Muat ulang halaman.');
            if ($p->has_variants || in_array($o->id, $p->off_outlets ?? [], true) || ! self::sellable($p, $o, $now)) {
                throw new Fail("{$p->name} sedang tidak tersedia.");
            }
            if ($p->track_stock && ! $s['allow_negative'] && Stock::where('outlet_id', $o->id)->where('product_id', $p->id)->value('qty_m') < $qtyBy[$p->id]) {
                throw new Fail("Stok {$p->name} tidak cukup.");
            }
            $mods = [];
            $pick = (array) ($l['modifier_ids'] ?? []);
            foreach ($p->modifier_group_ids ?? [] as $gid) {
                if (! $g = $groups[$gid] ?? null) {
                    continue;
                }
                $sel = array_values(array_filter($g->options, fn ($x) => in_array($x['id'], $pick, true)));
                if (count($sel) < $g->min_select || count($sel) > max(1, $g->max_select)) {
                    throw new Fail("Pilihan {$g->name} untuk {$p->name} belum sesuai.");
                }
                foreach ($sel as $x) {
                    $mods[] = ['id' => $x['id'], 'name' => $x['name'], 'price' => (int) $x['price'], 'qty' => 1, 'product_id' => $x['product_id'] ?? null, 'qty_m' => (int) ($x['qty_m'] ?? 0)];
                }
            }
            $lines[] = ['id' => (string) Str::uuid7(), 'product_id' => $p->id, 'parent_id' => $p->parent_id, 'category_id' => $p->category_id, 'name' => $p->name.($p->variant_name ? " - {$p->variant_name}" : ''), 'unit' => $p->unit,
                'qty_m' => max(1, min(999, (int) ($l['qty'] ?? 1))) * 1000, 'price' => Promos::price($p->toArray(), $o->id, $level, $qtyBy[$p->id]), 'modifiers' => $mods, 'note' => mb_substr((string) ($l['note'] ?? ''), 0, 150) ?: null,
                'station_id' => $p->station_id ?? \App\Models\Category::whereKey($p->category_id)->value('station_id'), 'course' => $p->course, 'line_rev' => (int) (microtime(true) * 1000), 'sort' => $i,
                'kitchen' => 'antre', 'sent_at' => $table || $channel === 'kiosk' ? now()->toIso8601ZuluString() : null];
        }
        $phone = Phone::norm($d['phone'] ?? null);
        $cust = $phone ? Customer::where('phone', $phone)->first() : null;
        $ctx = ['outlet_id' => $o->id, 'channel' => $channel, 'customer' => null, 'date' => $now->toDateString(), 'time' => $now->format('H:i'), 'dow' => $now->dayOfWeek];
        foreach (Promos::apply($lines, Promo::where('active', true)->get()->map->toArray()->all(), $ctx) as $lid => $pr) {
            foreach ($lines as &$l) {
                if ($l['id'] === $lid) {
                    $l['promo_id'] = $pr['promo_id'];
                    $l['promo_amount'] = $pr['amount'];
                }
            }
            unset($l);
        }
        // Pelanggan yang sudah punya bill di meja ini menambah ke bill yang sama.
        $open = $table ? Order::where('table_id', $table->id)->where('status', 'buka')->where('kind', 'jual')->latest('opened_at')->first() : null;
        $delivery = $channel === 'online' && ! empty($d['address']);
        $kurir = null;
        if ($delivery && Courier::provider($s)) {
            $kurir = Courier::pick($o, (string) ($d['postal'] ?? ''), $lines, (string) ($d['courier'] ?? ''));
        }
        $owner = User::with('role')->where('active', true)->get()->first(fn ($u) => $u->can_do('pengaturan')) ?? throw new Fail('Toko belum siap menerima pesanan.');
        $day = $now->toDateString();
        $payload = $open ? ['id' => $open->id, 'outlet_id' => $o->id, 'cfg' => $open->cfg, 'discount' => $open->discount, 'delivery_fee' => $open->delivery_fee, 'tip' => $open->tip, 'lines' => $lines] : [
            'id' => (string) Str::uuid7(), 'outlet_id' => $o->id, 'no' => strtoupper(substr($channel, 0, 2)).'-'.$now->format('ymd').'-'.Counter::next("pub-{$o->id}-$day"), 'kind' => 'jual', 'channel' => $channel,
            'stage' => $channel === 'online' ? 'baru' : null, 'table_id' => $table?->id, 'customer_id' => $cust?->id, 'guest_name' => mb_substr((string) ($d['name'] ?? ''), 0, 60) ?: null, 'guest_phone' => $phone,
            'note' => $d['note'] ?? null, 'queue_no' => $table ? null : Counter::next("antre-{$o->id}-$day"), 'cfg' => self::cfg($s, $channel), 'delivery_fee' => $kurir ? $kurir['price'] : ($delivery ? $s['store_delivery_fee'] : 0),
            'meta' => ['publik' => $channel, 'alamat' => $delivery ? mb_substr($d['address'], 0, 300) : null, 'ambil' => $d['pickup_at'] ?? null] + ($kurir ? ['kodepos' => $d['postal'], 'kurir' => $kurir['id'], 'kurir_nama' => $kurir['name']] : []), 'lines' => $lines];
        $order = SaleService::put($payload, $owner);
        Audit::log('pesanan_publik', "Pesanan $channel {$order->no} ".Audit::rp($order->total).($table ? " dari meja {$table->name}" : ''), ['outlet_id' => $o->id, 'subject_type' => 'order', 'subject_id' => $order->id]);
        Hooks::fire('pesanan.baru', ['id' => $order->id, 'no' => $order->no, 'channel' => $channel, 'total' => $order->total]);

        return $order;
    }

    public static function cfg(array $s, string $channel): array
    {
        return ['tax_name' => $s['tax_name'], 'tax_type' => $s['tax_type'], 'tax_bp' => $s['tax_type'] === 'none' ? 0 : $s['tax_bp'], 'tax_inclusive' => $s['tax_inclusive'],
            'service_bp' => in_array($channel, $s['service_channels'], true) ? $s['service_bp'] : 0, 'service_base' => $s['service_base'], 'round_to' => $s['round_to'], 'round_mode' => $s['round_mode']];
    }

    /** Yang boleh dilihat pemegang tautan struk. */
    public static function receipt(Order $o): array
    {
        $o->loadMissing('items', 'payments', 'refunds');
        $out = Outlet::find($o->outlet_id);
        $s = Settings::for($out);

        return ['no' => $o->no, 'status' => $o->status, 'stage' => $o->stage, 'kind' => $o->kind, 'channel' => $o->channel, 'queue_no' => $o->queue_no, 'guest_name' => $o->guest_name, 'opened_at' => $o->opened_at?->toIso8601ZuluString(), 'sold_at' => $o->sold_at?->toIso8601ZuluString(),
            'business' => Ctx::business()->name, 'outlet' => $out->only(['name', 'address', 'phone']), 'header' => $s['receipt_header'], 'footer' => $s['receipt_footer'], 'logo' => $s['receipt_logo'], 'timezone' => $s['timezone'],
            'cfg' => $o->cfg, 'items' => $o->items->where('voided', false)->map(fn ($i) => $i->only(['name', 'unit', 'qty_m', 'price', 'modifiers', 'gross', 'item_discount', 'note', 'kitchen', 'refunded_m']) + ['sn' => $i->meta['sn'] ?? null])->values(),
            'totals' => $o->only(['gross', 'item_discount', 'order_discount', 'service', 'tax', 'delivery_fee', 'tip', 'rounding', 'total', 'paid', 'refunded', 'points_earned']),
            'payments' => $o->payments->where('reversed', false)->map(fn ($p) => $p->only(['method', 'amount', 'tendered', 'change']))->values(),
            'history' => $o->meta['riwayat'] ?? [], 'unit' => $o->meta['unit'] ?? null, 'ready_at' => $o->meta['janji_selesai'] ?? null,
            'shipment' => ($k = \App\Models\Shipment::where('order_id', $o->id)->whereNotIn('status', ['cancelled', 'gagal', 'rejected'])->latest()->first()) ? array_diff_key(Courier::view(Courier::refresh($k)), ['id' => 1, 'order_id' => 1, 'price' => 1]) : null,
            'can_feedback' => $o->status === 'selesai' && ! \App\Models\Feedback::where('order_id', $o->id)->exists()];
    }
}
