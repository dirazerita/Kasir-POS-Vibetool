<?php

namespace App\Services;

use App\Models\CashMove;
use App\Models\Customer;
use App\Models\CustomerPackage;
use App\Models\CustomerTier;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Outlet;
use App\Models\Payment;
use App\Models\PaymentIntent;
use App\Models\PriceLevel;
use App\Models\Product;
use App\Models\Refund;
use App\Models\Shift;
use App\Models\User;
use App\Services\Payments\Intents;
use App\Support\Audit;
use App\Support\Ctx;
use App\Support\Fail;
use App\Support\Pin;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

class SaleService
{
    public const METHODS = ['tunai', 'qris', 'qris_dinamis', 'kartu', 'edc', 'ewallet', 'transfer', 'link', 'kartu_hadiah', 'saldo', 'tempo', 'tukar', 'kanal'];

    /** Cara bayar yang diperiksa server, jadi tidak mungkin dilakukan saat offline. */
    public const ONLINE = ['qris_dinamis', 'link', 'kartu_hadiah', 'saldo'];

    private const HEAD = ['kind', 'channel', 'stage', 'queue_no', 'table_id', 'customer_id', 'guest_name', 'guest_phone', 'pax', 'shift_id', 'note', 'meta', 'channel_ref', 'due_date'];

    // ------------------------------------------------------------------ hak

    /**
     * Pelaku boleh bila punya haknya sendiri, atau ada tanda tangan atasan yang punya.
     * Pesan yang ditandatangani: "setuju|aksi|id|rincian".
     */
    public static function approver(User $actor, string $perm, array $approvals, string $action, string $subject, string $detail = ''): ?User
    {
        if ($actor->can_do($perm)) {
            return $actor;
        }
        foreach ($approvals as $a) {
            if (($a['action'] ?? null) !== $action) {
                continue;
            }
            $u = User::with('role')->find($a['user_id'] ?? '');
            if ($u && $u->can_do($perm) && Pin::valid($u, "setuju|$action|$subject|$detail", $a['proof'] ?? null)) {
                return $u;
            }
        }

        return null;
    }

    private static function when(?string $iso): CarbonImmutable
    {
        try {
            $t = $iso ? CarbonImmutable::parse($iso)->utc() : CarbonImmutable::now();
        } catch (\Throwable) {
            $t = CarbonImmutable::now();
        }

        return $t->greaterThan(CarbonImmutable::now()->addMinutes(5)) ? CarbonImmutable::now() : $t;
    }

    private static function uuid(?string $id, string $what): string
    {
        return is_string($id) && Str::isUuid($id) ? strtolower($id) : throw new Fail("Nomor $what tidak sah.");
    }

    // ------------------------------------------------------------------ pesanan terbuka

    /** Simpan pesanan terbuka. Baris digabung satu per satu, versi baris terbaru yang menang. */
    public static function put(array $d, User $actor): Order
    {
        $outlet = \App\Support\Perm::outlet($d['outlet_id'] ?? null, $actor);
        $id = self::uuid($d['id'] ?? null, 'pesanan');
        $o = Order::lockForUpdate()->find($id);
        if ($o && $o->status !== 'buka') {
            return $o; // sudah dibayar atau dibatalkan di perangkat lain
        }
        if (! $o) {
            $o = self::fresh($id, $d, $outlet);
        }
        if ($o->outlet_id !== $outlet->id) {
            throw new Fail('Pesanan milik outlet lain.');
        }
        foreach (self::HEAD as $k) {
            if (array_key_exists($k, $d)) {
                $o->$k = $d[$k];
            }
        }
        $o->cfg = $d['cfg'] ?? $o->cfg;
        $o->discount = $d['discount'] ?? null;
        $o->delivery_fee = max(0, (int) ($d['delivery_fee'] ?? 0));
        $o->tip = max(0, (int) ($d['tip'] ?? 0));
        self::refs($o);
        $o->save();
        self::mergeLines($o, $d['lines'] ?? [], $actor);
        self::retotal($o);

        return $o->load('items', 'payments');
    }

    private static function fresh(string $id, array $d, Outlet $outlet): Order
    {
        $no = mb_substr((string) ($d['no'] ?? ''), 0, 30) ?: $outlet->code.'-'.\App\Support\Counter::next('order-'.$outlet->id);
        if (Order::withTrashed()->where('no', $no)->exists()) {
            $no .= '-'.strtoupper(substr($id, -4));
        }

        return new Order(['id' => $id, 'outlet_id' => $outlet->id, 'no' => $no, 'token' => Str::random(24), 'status' => 'buka',
            'device_id' => Ctx::$device?->id, 'opened_at' => self::when($d['opened_at'] ?? null)]);
    }

    /** Rujukan harus milik usaha yang sama. */
    private static function refs(Order $o): void
    {
        foreach (['customer_id' => Customer::class, 'table_id' => \App\Models\DiningTable::class, 'shift_id' => Shift::class] as $k => $cls) {
            if ($o->$k && ! $cls::withTrashed()->whereKey($o->$k)->exists()) {
                if ($k === 'shift_id') {
                    throw new Fail('Shift tidak ditemukan.');
                }
                $o->$k = null;
            }
        }
        $o->guest_name = $o->guest_name ? mb_substr($o->guest_name, 0, 100) : null;
        $o->note = $o->note ? mb_substr($o->note, 0, 500) : null;
        $o->pax = max(1, min(500, (int) $o->pax));
    }

    private static function mergeLines(Order $o, array $lines, User $actor): void
    {
        if (count($lines) > 500) {
            throw new Fail('Terlalu banyak baris dalam satu transaksi.');
        }
        $have = $o->items()->get()->keyBy('id');
        $products = Product::withTrashed()->whereIn('id', array_filter(array_column($lines, 'product_id')))->get()->keyBy('id');
        foreach ($lines as $i => $l) {
            $id = self::uuid($l['id'] ?? null, 'baris');
            $rev = (int) ($l['line_rev'] ?? 0);
            $it = $have[$id] ?? null;
            if ($it && $rev <= $it->line_rev) {
                continue;
            }
            if (! $it && OrderItem::whereKey($id)->exists()) {
                throw new Fail('Baris barang sudah dipakai transaksi lain.');
            }
            $p = $products[$l['product_id'] ?? ''] ?? null;
            $wasSent = $it?->sent_at;
            $it ??= new OrderItem(['id' => $id, 'order_id' => $o->id]);
            if ($wasSent && ! $it->voided && ! empty($l['voided']) && empty($l['meta']['moved_to'])) {
                Audit::log('batal_item', "{$actor->name} membatalkan {$it->name} setelah dikirim ke dapur ({$o->no})",
                    ['outlet_id' => $o->outlet_id, 'subject_type' => 'order', 'subject_id' => $o->id, 'user_id' => $actor->id, 'warn' => true]);
            }
            $it->fill(self::line($l, $p, $i))->fill(['line_rev' => $rev]);
            // Tahap dapur diatur lewat setStatus; kiriman lama tidak boleh memundurkannya.
            $it->kitchen = self::laterStage($it->getOriginal('kitchen'), $l['kitchen'] ?? null);
            $it->sent_at = ! empty($l['sent_at']) ? self::when($l['sent_at']) : $it->sent_at;
            $it->save();
        }
    }

    private const STAGES = ['antre' => 1, 'masak' => 2, 'siap' => 3, 'saji' => 4];

    private static function laterStage(?string $a, ?string $b): ?string
    {
        return (self::STAGES[$a ?? ''] ?? 0) >= (self::STAGES[$b ?? ''] ?? 0) ? $a : $b;
    }

    private static function line(array $l, ?Product $p, int $i): array
    {
        $mods = array_slice(array_map(fn ($m) => ['id' => $m['id'] ?? null, 'name' => mb_substr((string) ($m['name'] ?? ''), 0, 100), 'price' => max(0, (int) ($m['price'] ?? 0)),
            'qty' => max(1, (int) ($m['qty'] ?? 1)), 'product_id' => $m['product_id'] ?? null, 'qty_m' => (int) ($m['qty_m'] ?? 0)], $l['modifiers'] ?? []), 0, 50);

        return [
            'product_id' => $p?->id, 'category_id' => $p?->category_id, 'name' => mb_substr((string) ($l['name'] ?? $p?->name ?? 'Barang'), 0, 200),
            'unit' => mb_substr((string) ($l['unit'] ?? $p?->unit ?? 'pcs'), 0, 20), 'factor_m' => max(1, (int) ($l['factor_m'] ?? 1000)),
            'qty_m' => max(0, (int) ($l['qty_m'] ?? 0)), 'price' => max(0, (int) ($l['price'] ?? 0)), 'modifiers' => $mods,
            'discount' => ! empty($l['discount']['value']) ? ['type' => $l['discount']['type'] === 'pct' ? 'pct' : 'amt', 'value' => (int) $l['discount']['value'], 'reason' => mb_substr((string) ($l['discount']['reason'] ?? ''), 0, 100)] : null,
            'promo_id' => $l['promo_id'] ?? null, 'promo_amount' => max(0, (int) ($l['promo_amount'] ?? 0)), 'tax_exempt' => (bool) ($p?->tax_exempt ?? $l['tax_exempt'] ?? false),
            'note' => isset($l['note']) ? mb_substr((string) $l['note'], 0, 250) : null, 'staff_id' => $l['staff_id'] ?? null, 'station_id' => $l['station_id'] ?? null,
            'course' => (int) ($l['course'] ?? 0), 'meta' => $l['meta'] ?? null, 'voided' => (bool) ($l['voided'] ?? false), 'sort' => (int) ($l['sort'] ?? $i),
        ];
    }

    /** Hitung ulang total pesanan terbuka dan catat perubahan supaya perangkat lain menariknya. */
    public static function retotal(Order $o): array
    {
        $o->load('items');
        $c = Cart::calc(['lines' => $o->items->map(fn ($i) => $i->only(['id', 'qty_m', 'price', 'modifiers', 'discount', 'promo_amount', 'tax_exempt', 'voided']))->all(),
            'cfg' => $o->cfg ?? [], 'discount' => $o->discount, 'delivery_fee' => $o->delivery_fee, 'tip' => $o->tip,
            'voucher_amount' => $o->voucher_amount, 'points_amount' => $o->points_amount]);
        self::applyTotals($o, $c);
        // Rincian per baris ikut disimpan supaya tagihan sementara dan faktur pesanan terbuka menampilkan nilainya.
        $t = collect($c['lines'])->keyBy('id');
        foreach ($o->items as $it) {
            if ($v = $t[$it->id] ?? null) {
                $it->fill(array_intersect_key($v, array_flip(['gross', 'item_discount', 'order_discount', 'net', 'service', 'tax', 'total'])))->save();
            }
        }
        $o->rev = 0; // paksa revisi baru walau hanya barisnya yang berubah
        $o->save();

        return $c;
    }

    private static function applyTotals(Order $o, array $c): void
    {
        foreach (['gross', 'item_discount', 'order_discount', 'net', 'service', 'tax', 'delivery_fee', 'tip', 'rounding', 'total'] as $k) {
            $o->$k = $c[$k];
        }
    }

    public static function setStatus(array $d, User $actor): Order
    {
        $o = Order::lockForUpdate()->find($d['order_id'] ?? '') ?? throw new Fail('Pesanan tidak ditemukan.');
        \App\Support\Perm::outlet($o->outlet_id, $actor);
        $st = $d['status'] ?? '';
        if (isset(self::STAGES[$st])) {
            foreach ($o->items()->whereIn('id', $d['line_ids'] ?? [])->get() as $it) {
                $it->kitchen = $st;
                if ($st === 'siap') {
                    $it->ready_at = self::when($d['at'] ?? null);
                }
                $it->save();
            }
        }
        if (! empty($d['stage'])) {
            $o->stage = mb_substr($d['stage'], 0, 20);
            $o->meta = array_merge($o->meta ?? [], ['riwayat' => array_slice(array_merge($o->meta['riwayat'] ?? [], [['tahap' => $o->stage, 'at' => now()->toIso8601ZuluString(), 'oleh' => $actor->name]]), -30)]);
        }
        $o->rev = 0;
        $o->save();

        return $o->load('items', 'payments');
    }

    /** Batalkan pesanan terbuka. Uang muka dikembalikan atau hangus. */
    public static function cancel(array $d, User $actor): Order
    {
        $o = Order::lockForUpdate()->with('items', 'payments')->find($d['order_id'] ?? '') ?? throw new Fail('Pesanan tidak ditemukan.');
        $outlet = \App\Support\Perm::outlet($o->outlet_id, $actor);
        if ($o->status !== 'buka') {
            return $o;
        }
        $sent = $o->items->contains(fn ($i) => $i->sent_at && ! $i->voided);
        $deposit = (int) $o->payments->where('reversed', false)->sum('amount');
        $by = $sent || $deposit ? self::approver($actor, 'kasir.void', $d['approvals'] ?? [], 'void', $o->id) : $actor;
        if (! $by) {
            throw new Fail('Membatalkan pesanan ini perlu persetujuan atasan.');
        }
        [$date] = Settings::local(now(), Settings::for($outlet));
        if ($deposit > 0) {
            if (! isset($d['refund_amount'])) {
                throw new Fail('Pesanan ini punya uang muka. Tentukan dulu berapa yang dikembalikan.');
            }
            $back = max(0, min($deposit, (int) $d['refund_amount']));
            $method = in_array($d['refund_method'] ?? 'tunai', ['tunai', 'transfer'], true) ? ($d['refund_method'] ?? 'tunai') : 'tunai';
            Books::post("batal|{$o->id}", $date, "Batal {$o->no}", ['2103' => $deposit, Books::cashAccount($method) => -$back, '4107' => -($deposit - $back)], $o->outlet_id, 'batal', $o->id);
            if ($back > 0 && $method === 'tunai' && ! empty($d['shift_id']) && Shift::whereKey($d['shift_id'])->whereNull('closed_at')->exists()) {
                CashMove::create(['shift_id' => $d['shift_id'], 'type' => 'keluar', 'amount' => $back, 'reason' => "Kembalikan uang muka {$o->no}", 'user_id' => $actor->id]);
            }
        }
        $o->fill(['status' => 'batal', 'void_reason' => mb_substr((string) ($d['reason'] ?? ''), 0, 250), 'voided_by' => $by->id])->save();
        Audit::log('batal_pesanan', "{$actor->name} membatalkan pesanan {$o->no} ".Audit::rp($o->total).($o->void_reason ? ": {$o->void_reason}" : ''),
            ['outlet_id' => $o->outlet_id, 'subject_type' => 'order', 'subject_id' => $o->id, 'user_id' => $actor->id, 'approver_id' => $by->id, 'warn' => $sent]);

        return $o;
    }

    /** Uang muka untuk pesanan terbuka (pre-order, servis, sewa, layaway). */
    public static function deposit(array $d, User $actor): Order
    {
        $o = Order::lockForUpdate()->find($d['order_id'] ?? '') ?? throw new Fail('Pesanan tidak ditemukan.');
        $outlet = \App\Support\Perm::outlet($o->outlet_id, $actor);
        if ($o->status !== 'buka') {
            throw new Fail('Pesanan sudah ditutup.');
        }
        $s = Settings::for($outlet);
        $p = $d['payment'] ?? [];
        if (in_array($p['method'] ?? '', ['tempo', 'tukar', 'kanal'], true)) {
            throw new Fail('Cara bayar ini tidak bisa untuk uang muka.');
        }
        $have = (int) $o->payments()->where('reversed', false)->sum('amount');
        if ((int) ($p['amount'] ?? 0) <= 0 || $have + (int) $p['amount'] > $o->total) {
            throw new Fail('Uang muka harus lebih dari nol dan tidak melebihi total.');
        }
        $pay = self::payment($o, $p, $actor, $s, self::when($p['paid_at'] ?? null), $d['shift_id'] ?? null, true);
        if ($pay) {
            Books::post("dp|{$pay->id}", $pay->business_date->toDateString(), "Uang muka {$o->no}",
                [Books::cashAccount($pay->method) => $pay->amount - $pay->fee, '5203' => $pay->fee, '2103' => -$pay->amount], $o->outlet_id, 'dp', $o->id);
        }
        $o->paid = (int) $o->payments()->where('reversed', false)->sum('amount');
        $o->rev = 0;
        $o->save();

        return $o->load('items', 'payments');
    }

    private static function payment(Order $o, array $p, User $actor, array $s, CarbonImmutable $at, ?string $shiftId, bool $deposit = false): ?Payment
    {
        $id = self::uuid($p['id'] ?? null, 'pembayaran');
        if (Payment::whereKey($id)->where('order_id', $o->id)->exists()) {
            return null;
        }
        if (Payment::withoutGlobalScopes()->whereKey($id)->exists()) {
            throw new Fail('Nomor pembayaran sudah dipakai.');
        }
        $m = $p['method'] ?? '';
        if (! in_array($m, self::METHODS, true)) {
            throw new Fail('Cara bayar tidak dikenal.');
        }
        $amt = (int) ($p['amount'] ?? 0);
        if ($amt <= 0) {
            throw new Fail('Nilai pembayaran harus lebih dari nol.');
        }
        $verified = $m === 'tunai';
        $intent = null;
        $ref = isset($p['ref']) ? mb_substr((string) $p['ref'], 0, 100) : null;
        switch ($m) {
            case 'qris_dinamis':
            case 'link':
            case 'edc':
                $intent = PaymentIntent::lockForUpdate()->find($p['intent_id'] ?? '');
                if (! $intent || $intent->order_id !== $o->id || $intent->status !== 'lunas' || $intent->amount !== $amt) {
                    throw new Fail('Pembayaran online ini belum lunas menurut penyedia pembayaran.');
                }
                if (($intent->kind === 'edc') !== ($m === 'edc')) {
                    throw new Fail('Cara bayar tidak cocok dengan tagihannya.');
                }
                if (! Intents::real($intent)) {
                    throw new Fail('Ini pembayaran uji, uangnya tidak berpindah. Tidak bisa menyelesaikan penjualan sungguhan.');
                }
                if (Payment::where('intent_id', $intent->id)->exists()) {
                    throw new Fail('Pembayaran online ini sudah dipakai.');
                }
                $verified = true;
                $ref = $intent->provider_ref ?? $intent->external_id;
                break;
            case 'kartu_hadiah':
                $ref = Ledger::giftCard((string) $ref, -$amt)->code;
                $verified = true;
                break;
            case 'saldo':
                if (! $o->customer_id) {
                    throw new Fail('Pilih pelanggan dulu untuk memakai saldo.');
                }
                Ledger::add($o->customer_id, 'saldo', -$amt, "bayar|$id", ['ref_type' => 'order', 'ref_id' => $o->id]);
                $verified = true;
                break;
            case 'tempo':
                if (! $o->customer_id) {
                    throw new Fail('Jual tempo harus memilih pelanggan.');
                }
                $debt = Ledger::add($o->customer_id, 'piutang', $amt, "bayar|$id", ['ref_type' => 'order', 'ref_id' => $o->id, 'due_date' => $o->due_date?->toDateString()]);
                $limit = (int) Customer::whereKey($o->customer_id)->value('credit_limit');
                if ($debt > $limit) {
                    self::flag($o, 'piutang', 'Piutang '.Audit::rp($debt).' melebihi batas '.Audit::rp($limit));
                }
                break;
            case 'tukar':
                $r = Refund::lockForUpdate()->find($ref ?? '');
                $can = $r ? collect($r->payouts)->where('method', 'tukar')->sum('amount') - $r->exchange_used : 0;
                if ($amt > $can) {
                    throw new Fail('Nilai tukar barang tidak cukup.');
                }
                $r->exchange_used += $amt;
                $r->save();
                $verified = true;
                break;
        }
        $fee = match (true) {
            $m === 'qris' || $m === 'qris_dinamis' => $amt <= $s['qris_free_until'] ? 0 : Cart::mulDiv($amt, $s['qris_fee_bp'], 10000),
            $m === 'kartu' || $m === 'edc' => Cart::mulDiv($amt, $s['edc_fee_bp'], 10000),
            $m === 'kanal' => Cart::mulDiv($amt, min(10000, (int) PriceLevel::where('channel', $o->channel)->value('channel_fee_bp')), 10000),
            default => 0,
        };
        $tender = $m === 'tunai' ? max($amt, (int) ($p['tendered'] ?? $amt)) : $amt;

        return Payment::create(['id' => $id, 'outlet_id' => $o->outlet_id, 'order_id' => $o->id, 'shift_id' => $shiftId, 'method' => $m, 'amount' => $amt,
            'tendered' => $tender, 'change' => $tender - $amt, 'fee' => $fee, 'ref' => $ref, 'intent_id' => $intent?->id, 'verified' => $verified, 'is_deposit' => $deposit,
            'currency' => isset($p['currency']) ? mb_substr($p['currency'], 0, 3) : null, 'fx_rate' => $p['fx_rate'] ?? null, 'fx_amount_c' => $p['fx_amount_c'] ?? null,
            'paid_at' => $at, 'business_date' => Settings::local($at, $s)[0], 'user_id' => $actor->id]);
    }

    private static function flag(Order $o, string $code, string $text): void
    {
        $o->flags = array_merge($o->flags ?? [], [['code' => $code, 'text' => $text]]);
    }

    // ------------------------------------------------------------------ selesai bayar

    /** Tutup penjualan. Aman dikirim berulang: pesanan yang sudah selesai dikembalikan apa adanya. */
    public static function complete(array $d, User $actor): Order
    {
        $outlet = \App\Support\Perm::outlet($d['outlet_id'] ?? null, $actor);
        $s = Settings::for($outlet);
        $id = self::uuid($d['id'] ?? null, 'transaksi');
        $o = Order::lockForUpdate()->find($id);
        if ($o && $o->status === 'selesai') {
            // Kiriman ulang membawa pembayaran yang sama. Pembayaran lain berarti uangnya diterima dua kali.
            $o->load('items', 'payments');
            foreach ($d['payments'] ?? [] as $p) {
                if (! $o->payments->contains('id', strtolower($p['id'] ?? '')) && (empty($p['intent_id']) || ! $o->payments->contains('intent_id', $p['intent_id']))) {
                    throw new Fail('Transaksi ini sudah lunas dengan pembayaran lain. Kembalikan '.Audit::rp((int) ($p['amount'] ?? 0)).' yang baru diterima.');
                }
            }

            return $o;
        }
        if ($o && $o->status !== 'buka') {
            throw new Fail('Pesanan ini sudah dibatalkan di perangkat lain.');
        }
        $o ??= self::fresh($id, $d, $outlet);
        if ($o->outlet_id !== $outlet->id) {
            throw new Fail('Pesanan milik outlet lain.');
        }
        foreach (self::HEAD as $k) {
            if (array_key_exists($k, $d)) {
                $o->$k = $d[$k];
            }
        }
        $o->flags = null;
        $o->cfg = $d['cfg'] ?? [];
        $o->discount = $d['discount'] ?? null;
        $o->delivery_fee = max(0, (int) ($d['delivery_fee'] ?? 0));
        $o->tip = max(0, (int) ($d['tip'] ?? 0));
        $o->cashier_id = $actor->id;
        $o->device_id = Ctx::$device?->id ?? $o->device_id;
        self::refs($o);
        $at = self::when($d['sold_at'] ?? null);
        [$date, $hour] = Settings::local($at, $s);
        if ($o->shift_id) {
            $shift = Shift::find($o->shift_id);
            if (! $shift || $shift->outlet_id !== $outlet->id) {
                throw new Fail('Shift bukan milik outlet ini.');
            }
            if ($shift->closed_at && $at->greaterThan($shift->closed_at)) {
                self::flag($o, 'shift', 'Masuk setelah shift ditutup');
            }
        }
        $o->save();
        self::mergeLines($o, $d['lines'] ?? [], $actor);

        // Baris yang tidak dikenal kasir ini (ditambah pelayan lain di detik terakhir) tidak boleh ikut diam-diam.
        $sent = array_column($d['lines'] ?? [], 'id');
        $items = $o->items()->get();
        $extra = $items->where('voided', false)->whereNotIn('id', array_map('strtolower', $sent));
        if ($extra->isNotEmpty()) {
            throw new Fail('Ada pesanan tambahan dari perangkat lain: '.$extra->pluck('name')->join(', ').'. Muat ulang pesanan lalu bayar lagi.');
        }
        $lines = $items->where('voided', false)->values();
        if ($lines->isEmpty()) {
            throw new Fail('Transaksi kosong.');
        }

        $voucher = max(0, (int) ($d['voucher_amount'] ?? 0));
        $pointsUsed = max(0, (int) ($d['points_used'] ?? 0));
        $cash = collect($d['payments'] ?? [])->contains(fn ($p) => ($p['method'] ?? '') === 'tunai') || $o->payments()->where('method', 'tunai')->where('is_deposit', true)->exists();
        $in = ['lines' => $lines->map(fn ($i) => $i->only(['id', 'qty_m', 'price', 'modifiers', 'discount', 'promo_amount', 'tax_exempt']))->all(), 'cfg' => $o->cfg,
            'discount' => $o->discount, 'delivery_fee' => $o->delivery_fee, 'tip' => $o->tip, 'voucher_amount' => $voucher, 'points_amount' => $pointsUsed * $s['point_value']];
        $c = Cart::calc($in);
        $rounding = (int) ($d['totals']['rounding'] ?? 0);
        if ($rounding !== 0) {
            // Pembulatan hanya untuk pembayaran yang ada tunainya, dan tidak pernah lebih dari satu langkah pembulatan.
            if (! $cash || abs($rounding) >= max(1, (int) ($o->cfg['round_to'] ?? 0)) || (int) ($o->cfg['round_to'] ?? 0) > 1000) {
                throw new Fail('Pembulatan tidak sah.');
            }
            $c['rounding'] = $rounding;
            $c['total'] += $rounding;
        }
        if ($c['total'] !== (int) ($d['totals']['total'] ?? -1)) {
            throw new Fail('Hitungan total berbeda dengan server ('.Audit::rp($c['total']).' dan '.Audit::rp((int) ($d['totals']['total'] ?? 0)).').');
        }

        // Voucher dan poin: dipotong di server, sekali.
        if (! empty($d['voucher_code']) && $voucher > 0) {
            $before = $c['gross'] - $c['item_discount'] - $c['manual_discount'];
            $v = Ledger::voucher($d['voucher_code'], $before, $o->customer_id, $date, true);
            if ($voucher > $v['amount']) {
                throw new Fail('Nilai voucher tidak sesuai.');
            }
            $o->voucher_code = $v['voucher']->code;
        } elseif ($voucher > 0) {
            throw new Fail('Kode voucher kosong.');
        }
        $o->voucher_amount = $c['voucher_amount'];
        if ($pointsUsed > 0) {
            if (! $o->customer_id || $c['points_amount'] !== $pointsUsed * $s['point_value']) {
                throw new Fail('Poin yang dipakai tidak sesuai.');
            }
            Ledger::add($o->customer_id, 'poin', -$pointsUsed, "pakai|{$o->id}", ['ref_type' => 'order', 'ref_id' => $o->id]);
        }
        $o->points_used = $pointsUsed;
        $o->points_amount = $c['points_amount'];
        self::applyTotals($o, $c);
        self::review($o, $lines, $c, $s, $actor, $d['approvals'] ?? [], $outlet, $at);
        $tempo = (int) collect($d['payments'] ?? [])->where('method', 'tempo')->sum('amount');
        if ($tempo > 0 && ! self::approver($actor, 'pelanggan.piutang', $d['approvals'] ?? [], 'piutang', $o->id, (string) $tempo)) {
            self::flag($o, 'tempo', 'Jual tempo '.Audit::rp($tempo).' tanpa persetujuan');
        }

        // Pembayaran: jumlahnya harus tepat sama dengan total.
        $prev = $o->payments()->where('reversed', false)->get();
        $new = [];
        foreach ($d['payments'] ?? [] as $p) {
            // Pesanan dari pelanggan: pembayaran online-nya sudah dicatat sendiri begitu lunas.
            if ($prev->contains('id', strtolower($p['id'] ?? '')) || (! empty($p['intent_id']) && $prev->contains('intent_id', $p['intent_id']))) {
                continue;
            }
            if ($pay = self::payment($o, $p, $actor, $s, $at, $o->shift_id)) {
                $new[] = $pay;
            }
        }
        $dep = (int) $prev->sum('amount');
        $paid = $dep + array_sum(array_map(fn ($p) => $p->amount, $new));
        if ($paid !== $c['total']) {
            throw new Fail('Jumlah pembayaran '.Audit::rp($paid).' tidak sama dengan total '.Audit::rp($c['total']).'.');
        }

        // Stok, HPP, seri, paket prabayar.
        $j = [];
        $byId = collect($c['lines'])->keyBy('id');
        $products = Product::withTrashed()->whereIn('id', $lines->pluck('product_id')->filter())->get()->keyBy('id');
        $cogs = 0;
        foreach ($lines as $it) {
            $t = $byId[$it->id];
            $it->fill(['gross' => $t['gross'], 'item_discount' => $t['item_discount'], 'order_discount' => $t['order_discount'], 'net' => $t['net'],
                'service' => $t['service'], 'tax' => $t['tax'], 'total' => $t['total']]);
            if ($p = $products[$it->product_id] ?? null) {
                $qty = Cart::mulDiv($it->qty_m, $it->factor_m, 1000);
                [$it->cogs, $cr, $minus] = StockService::sell($outlet->id, $p, $qty, $it->modifiers ?? [], "jual|{$it->id}", ['ref_type' => 'order', 'ref_id' => $o->id, 'at' => $at]);
                foreach ($cr as $k => $v) {
                    $j[$k] = ($j[$k] ?? 0) + $v;
                }
                if ($minus) {
                    self::flag($o, 'stok', "Stok {$p->name} menjadi minus");
                }
                if ($p->track_serial && ! empty($it->meta['serials'])) {
                    StockService::sellSerials($p, $outlet->id, (array) $it->meta['serials'], $o->id);
                }
                if ($p->type === 'ppob') {
                    Ppob::attach($o, $it, $p);
                }
                if ($p->package_uses > 0) {
                    if (! $o->customer_id) {
                        throw new Fail("{$p->name} adalah paket prabayar, pilih pelanggannya dulu.");
                    }
                    CustomerPackage::firstOrCreate(['id' => $it->id], ['customer_id' => $o->customer_id, 'product_id' => $p->id, 'order_id' => $o->id, 'name' => $p->name,
                        'uses' => $p->package_uses * max(1, intdiv($it->qty_m, 1000)), 'expires_on' => $p->duration_min > 0 ? $at->addDays($p->duration_min)->toDateString() : null]);
                }
            }
            if ($pk = $it->meta['package_id'] ?? null) {
                $k = CustomerPackage::lockForUpdate()->find($pk);
                $n = max(1, intdiv($it->qty_m, 1000));
                if (! $k || $k->customer_id !== $o->customer_id || $k->used + $n > $k->uses || ($k->expires_on && $k->expires_on->toDateString() < $date)) {
                    throw new Fail('Paket prabayar tidak berlaku atau sudah habis.');
                }
                $k->used += $n;
                $k->save();
            }
            $cogs += $it->cogs;
            $it->save();
        }

        // Poin dan tingkat member.
        if ($o->customer_id) {
            $cu = Customer::lockForUpdate()->find($o->customer_id);
            if ($cu) {
                $cu->total_spend += $c['net'];
                $cu->visits++;
                $cu->last_visit_at = $at;
                Ledger::retier($cu);
                $cu->save();
                if ($s['points_per_rp'] > 0) {
                    $mult = (int) (CustomerTier::whereKey($cu->tier_id)->value('point_multiplier_bp') ?? 10000);
                    $o->points_earned = Cart::mulDiv(intdiv($c['net'], $s['points_per_rp']), $mult, 10000);
                    Ledger::add($cu->id, 'poin', $o->points_earned, "dapat|{$o->id}", ['ref_type' => 'order', 'ref_id' => $o->id]);
                }
            }
        }

        $incl = ! empty($o->cfg['tax_inclusive']);
        foreach ($new as $p) {
            $a = Books::cashAccount($p->method);
            $j[$a] = ($j[$a] ?? 0) + $p->amount - $p->fee;
            $j['5203'] = ($j['5203'] ?? 0) + $p->fee;
        }
        $j['2103'] = ($j['2103'] ?? 0) + $dep;
        $j['4101'] = -($c['gross'] - ($incl ? $c['tax'] : 0));
        $j['4104'] = $c['item_discount'] + $c['order_discount'];
        $j['4102'] = -$c['service'];
        $j['2102'] = -$c['tax'];
        $j['4103'] = -$c['delivery_fee'];
        $j['2106'] = -$c['tip'];
        $j['4105'] = -$c['rounding'];
        $j['5101'] = $cogs;
        Books::post("jual|{$o->id}", $date, "Penjualan {$o->no}", $j, $outlet->id, 'order', $o->id);

        $o->fill(['status' => 'selesai', 'paid' => $paid, 'cogs' => $cogs, 'sold_at' => $at, 'business_date' => $date, 'sold_hour' => $hour,
            'channel_fee' => array_sum(array_map(fn ($p) => $p->method === 'kanal' ? $p->fee : 0, $new))]);
        if ($at->lessThan(CarbonImmutable::now()->subDays(3))) {
            self::flag($o, 'lama', 'Terkirim lebih dari 3 hari setelah dijual');
        }
        $o->save();
        foreach ($o->flags ?? [] as $f) {
            Audit::log('perlu_dilihat', "{$o->no}: {$f['text']}", ['outlet_id' => $outlet->id, 'subject_type' => 'order', 'subject_id' => $o->id, 'user_id' => $actor->id, 'warn' => true, 'at' => $at]);
        }
        if (! empty($d['meta']['booking_id'])) {
            \App\Models\Booking::whereKey($d['meta']['booking_id'])->first()?->update(['status' => 'selesai', 'order_id' => $o->id]);
        }
        Hooks::fire('penjualan.selesai', ['id' => $o->id, 'no' => $o->no, 'total' => $o->total, 'outlet_id' => $outlet->id, 'sold_at' => $at->toIso8601ZuluString()]);

        return $o->load('items', 'payments');
    }

    /**
     * Penjualan yang sudah terjadi tidak ditolak hanya karena melanggar kebijakan (uangnya sudah berpindah tangan),
     * tetapi ditandai supaya pemilik melihatnya.
     */
    private static function review(Order $o, $lines, array $c, array $s, User $actor, array $approvals, Outlet $outlet, CarbonImmutable $at): void
    {
        $mine = \App\Services\PublicService::cfg($s, $o->channel ?? 'toko');
        $diff = array_filter(['tax_bp', 'service_bp'], fn ($k) => (int) ($o->cfg[$k] ?? 0) !== (int) $mine[$k]);
        if ($diff || ((int) $mine['tax_bp'] > 0 && (bool) ($o->cfg['tax_inclusive'] ?? false) !== (bool) $mine['tax_inclusive'])) {
            self::flag($o, 'tarif', 'Pajak atau service berbeda dengan Pengaturan');
        }
        $manual = $c['manual_discount'];
        foreach ($lines as $l) {
            if ($l->discount && empty($l->meta['package_id'])) {
                $g = Cart::mulDiv(Cart::unitPrice($l->toArray()), $l->qty_m, 1000);
                $manual += $l->discount['type'] === 'pct' ? Cart::mulDiv($g, min(10000, $l->discount['value']), 10000) : min($g, $l->discount['value']);
            }
        }
        if ($manual > 0 && $manual * 10000 > $c['gross'] * $s['discount_limit_bp']) {
            $by = self::approver($actor, 'kasir.diskon', $approvals, 'diskon', $o->id, (string) $manual);
            $by ? Audit::log('diskon', "Diskon ".Audit::rp($manual)." di {$o->no}, disetujui {$by->name}", ['outlet_id' => $outlet->id, 'subject_type' => 'order', 'subject_id' => $o->id, 'user_id' => $actor->id, 'approver_id' => $by->id])
                : self::flag($o, 'diskon', 'Diskon '.Audit::rp($manual).' melewati batas tanpa persetujuan');
        }
        // Harga di bawah katalog
        $level = $o->customer_id ? Customer::whereKey($o->customer_id)->value('price_level_id') : null;
        $level = PriceLevel::where('channel', $o->channel)->value('id') ?? $level;
        $low = [];
        foreach ($lines as $l) {
            $p = $l->product_id ? Product::find($l->product_id) : null;
            if (! $p || $p->open_price || $p->by_weight || ! empty($l->meta['package_id'])) {
                continue;
            }
            $unit = $l->factor_m !== 1000 ? collect($p->units ?? [])->first(fn ($u) => (int) $u['factor_m'] === $l->factor_m) ?? ['factor_m' => $l->factor_m] : null;
            // Harga grosir dihitung dari jumlah seluruh baris barang yang sama.
            $qty = $lines->where('product_id', $l->product_id)->where('factor_m', $l->factor_m)->sum('qty_m');
            if ($l->price < min(Promos::price($p->toArray(), $outlet->id, $level, $qty, $unit), Promos::price($p->toArray(), $outlet->id, $o->meta['level_id'] ?? null, $qty, $unit))) {
                $low[] = "{$l->name} ".Audit::rp($l->price);
            }
        }
        if ($low) {
            $by = self::approver($actor, 'kasir.harga', $approvals, 'harga', $o->id);
            if (! $by) {
                self::flag($o, 'harga', 'Dijual di bawah harga katalog: '.mb_substr(implode(', ', $low), 0, 300));
            }
        }
        // Potongan promo dihitung ulang dari promo yang berlaku.
        $cut = (int) $lines->sum('promo_amount');
        if ($cut > 0) {
            $l = $at->setTimezone($s['timezone']);
            $cu = $o->customer_id ? Customer::find($o->customer_id) : null;
            $promos = \App\Models\Promo::where('active', true)->get()->map->toArray()->all();
            if ($o->opened_at && $o->opened_at->diffInMinutes($at, true) > 10) {
                // Tagihan yang dibuka lebih awal boleh membawa promo jam saat dipesan.
                $promos = array_map(fn ($p) => ['time_from' => null, 'time_to' => null, 'days' => null] + $p, $promos);
            }
            $parent = Product::withTrashed()->whereIn('id', $lines->pluck('product_id')->filter())->pluck('parent_id', 'id');
            $ok = Promos::apply($lines->map(fn ($x) => $x->only(['id', 'product_id', 'category_id', 'qty_m', 'price', 'modifiers', 'discount']) + ['parent_id' => $parent[$x->product_id] ?? null])->all(), $promos,
                ['outlet_id' => $outlet->id, 'channel' => $o->channel ?? 'toko', 'customer' => $cu ? ['tier_id' => $cu->tier_id, 'birthday' => $cu->birthday?->toDateString()] : null, 'date' => $l->toDateString(), 'time' => $l->format('H:i'), 'dow' => $l->dayOfWeek]);
            $max = array_sum(array_column($ok, 'amount'));
            if ($cut > $max) {
                self::flag($o, 'promo', 'Potongan promo '.Audit::rp($cut).', seharusnya paling banyak '.Audit::rp($max));
            }
        }
    }

    // ------------------------------------------------------------------ void dan refund

    public static function void(array $d, User $actor): Order
    {
        $o = Order::lockForUpdate()->with('items', 'payments')->find($d['order_id'] ?? '') ?? throw new Fail('Transaksi tidak ditemukan.');
        $outlet = \App\Support\Perm::outlet($o->outlet_id, $actor);
        if ($o->status === 'void') {
            return $o;
        }
        if ($o->status !== 'selesai') {
            throw new Fail('Transaksi belum selesai, batalkan pesanannya saja.');
        }
        if ($o->refunded > 0 || $o->items->sum('refunded_m') > 0) {
            throw new Fail('Transaksi ini sudah pernah diretur, tidak bisa di-void.');
        }
        Ppob::guard($o);
        $s = Settings::for($outlet);
        $by = self::approver($actor, 'kasir.void', $d['approvals'] ?? [], 'void', $o->id);
        if (! $by && ! $s['void_needs_approval']) {
            $by = $actor;
        }
        if (! $by) {
            throw new Fail('Void perlu persetujuan atasan.');
        }
        $reason = trim((string) ($d['reason'] ?? ''));
        if ($reason === '') {
            throw new Fail('Alasan void wajib diisi.');
        }
        $shift = $o->shift_id ? Shift::find($o->shift_id) : null;
        // Void yang dibuat saat offline memakai waktu kejadiannya, bukan waktu tersambung.
        $today = Settings::local(self::when($d['voided_at'] ?? null), $s)[0];
        if (($shift && $shift->closed_at) || $o->business_date->toDateString() !== $today) {
            throw new Fail('Shift atau hari transaksi ini sudah ditutup. Pakai retur/refund.');
        }
        foreach ($o->payments->where('reversed', false) as $p) {
            if ($p->is_deposit) {
                throw new Fail('Transaksi dengan uang muka tidak bisa di-void. Pakai retur/refund.');
            }
            if ($p->intent_id) {
                throw new Fail('Pembayaran online tidak bisa di-void. Pakai retur/refund lalu kembalikan uangnya.');
            }
            match ($p->method) {
                'kartu_hadiah' => Ledger::giftCard($p->ref, $p->amount),
                'saldo' => Ledger::add($o->customer_id, 'saldo', $p->amount, "void|{$p->id}", ['ref_type' => 'order', 'ref_id' => $o->id]),
                'tempo' => Ledger::add($o->customer_id, 'piutang', -$p->amount, "void|{$p->id}", ['ref_type' => 'order', 'ref_id' => $o->id]),
                'tukar' => Refund::whereKey($p->ref)->first()?->decrement('exchange_used', $p->amount),
                default => null,
            };
            $p->update(['reversed' => true]);
        }
        foreach ($o->items->where('voided', false) as $it) {
            StockService::restore("jual|{$it->id}", 1, 1, "void|{$it->id}", ['ref_type' => 'order', 'ref_id' => $o->id, 'note' => "Void {$o->no}"]);
            if ($pk = $it->meta['package_id'] ?? null) {
                CustomerPackage::whereKey($pk)->first()?->decrement('used', max(1, intdiv($it->qty_m, 1000)));
            }
            if ($sold = CustomerPackage::find($it->id)) {
                if ($sold->used > 0) {
                    throw new Fail('Paket prabayar dari transaksi ini sudah dipakai.');
                }
                $sold->delete();
            }
        }
        \App\Models\Serial::where('order_id', $o->id)->update(['status' => 'ada', 'order_id' => null]);
        if ($o->voucher_code) {
            \App\Models\Voucher::where('code', $o->voucher_code)->where('used', '>', 0)->first()?->decrement('used');
        }
        self::unearn($o, $o->net, "void|{$o->id}", true);
        Books::reverse('order', $o->id, $today, "Void {$o->no}");
        $o->fill(['status' => 'void', 'void_reason' => mb_substr($reason, 0, 250), 'voided_by' => $by->id])->save();
        Audit::log('void', "Void {$o->no} ".Audit::rp($o->total).": $reason", ['outlet_id' => $o->outlet_id, 'subject_type' => 'order', 'subject_id' => $o->id,
            'user_id' => $actor->id, 'approver_id' => $by->id, 'warn' => true]);
        Hooks::fire('penjualan.void', ['id' => $o->id, 'no' => $o->no, 'total' => $o->total, 'reason' => $reason]);

        return $o;
    }

    /** Tarik poin yang didapat dan total belanja. Poin yang terlanjur dipakai membuat saldo poin minus, bukan menggagalkan retur. */
    private static function unearn(Order $o, int $net, string $uniq, bool $all = false): void
    {
        if (! $o->customer_id) {
            return;
        }
        $cu = Customer::withTrashed()->lockForUpdate()->find($o->customer_id);
        if (! $cu) {
            return;
        }
        $cu->total_spend = max(0, $cu->total_spend - $net);
        if ($all) {
            $cu->visits = max(0, $cu->visits - 1);
            Ledger::add($cu->id, 'poin', $o->points_used, "kembali|$uniq", ['ref_type' => 'order', 'ref_id' => $o->id]);
        }
        $cu->save();
        $pts = $o->net > 0 ? Cart::mulDiv($o->points_earned, min($net, $o->net), $o->net) : 0;
        Ledger::add($cu->id, 'poin', -$pts, "tarik|$uniq", ['ref_type' => 'order', 'ref_id' => $o->id, 'allow_negative' => true]);
    }

    public static function refund(array $d, User $actor): Refund
    {
        $id = self::uuid($d['id'] ?? null, 'refund');
        if ($old = Refund::find($id)) {
            return $old;
        }
        $o = Order::lockForUpdate()->with('items')->find($d['order_id'] ?? '') ?? throw new Fail('Transaksi tidak ditemukan.');
        $outlet = \App\Support\Perm::outlet($d['outlet_id'] ?? $o->outlet_id, $actor);
        if ($o->status !== 'selesai') {
            throw new Fail('Hanya transaksi yang sudah selesai yang bisa diretur.');
        }
        $s = Settings::for($outlet);
        $by = self::approver($actor, 'kasir.refund', $d['approvals'] ?? [], 'refund', $id);
        if (! $by && ! $s['refund_needs_approval']) {
            $by = $actor;
        }
        if (! $by) {
            throw new Fail('Refund perlu persetujuan atasan.');
        }
        $reason = trim((string) ($d['reason'] ?? ''));
        if ($reason === '') {
            throw new Fail('Alasan refund wajib diisi.');
        }
        if ($s['refund_days'] > 0 && $o->sold_at->lessThan(now()->subDays($s['refund_days'])) && ! $by->can_do('pengaturan')) {
            throw new Fail("Lewat {$s['refund_days']} hari sejak pembelian. Hanya pemilik yang bisa menyetujui.");
        }
        $at = self::when($d['refunded_at'] ?? null);
        [$date] = Settings::local($at, $s);
        $items = [];
        $sum = $net = $tax = $service = $cogs = $inv = 0;
        $other = []; // modal barang tanpa persediaan sendiri
        $map = $o->items->keyBy('id');
        foreach ($d['lines'] ?? [] as $l) {
            $it = $map[strtolower($l['line_id'] ?? '')] ?? throw new Fail('Barang tidak ada di transaksi ini.');
            $q = (int) ($l['qty_m'] ?? 0);
            if ($q <= 0 || $it->voided || $it->refunded_m + $q > $it->qty_m) {
                throw new Fail("Jumlah retur {$it->name} melebihi yang dibeli.");
            }
            if (isset($items[$it->id])) {
                throw new Fail('Barang yang sama muncul dua kali.');
            }
            $part = fn (int $v) => Cart::refundPart($v, $it->qty_m, $it->refunded_m, $q);
            $amt = $part($it->total);
            $restock = (bool) ($l['restock'] ?? true);
            Ppob::guard($o, [$it->id]);
            $back = 0;
            if ($restock) {
                $back = StockService::restore("jual|{$it->id}", $q, $it->qty_m, "retur|$id|{$it->id}", ['ref_type' => 'refund', 'ref_id' => $id, 'note' => "Retur {$o->no}", 'at' => $at], $outlet->id);
            }
            $sum += $amt;
            $net += $part($it->net);
            $tax += $part($it->tax);
            $service += $part($it->service);
            if ($back > 0) {
                $inv += $back;
                $cogs += $back;
            } elseif ($restock && ($v = $part($it->cogs)) > 0) {
                $acc = Product::withTrashed()->whereKey($it->product_id)->value('consignor_id') ? '2109' : '2108';
                $other[$acc] = ($other[$acc] ?? 0) + $v;
                $cogs += $v;
            }
            $it->refunded_m += $q;
            $it->refunded_amount += $amt;
            $it->save();
            if (! empty($l['serials'])) {
                \App\Models\Serial::where('order_id', $o->id)->whereIn('serial', (array) $l['serials'])->update(['status' => $restock ? 'ada' : 'hilang', 'order_id' => null, 'outlet_id' => $outlet->id]);
            }
            $items[$it->id] = ['line_id' => $it->id, 'product_id' => $it->product_id, 'name' => $it->name, 'qty_m' => $q, 'amount' => $amt, 'restock' => $restock];
        }
        if (! $items) {
            throw new Fail('Pilih barang yang diretur.');
        }
        $full = $o->items->where('voided', false)->every(fn ($i) => $i->refunded_m === $i->qty_m);
        $round = 0;
        if ($full) {
            $round = $o->rounding; // retur penuh mengembalikan persis yang dibayar (tanpa ongkir dan tip)
            $sum += $round;
        }
        $payouts = array_values(array_filter(array_map(fn ($p) => ['method' => $p['method'] ?? '', 'amount' => (int) ($p['amount'] ?? 0)], $d['payouts'] ?? []), fn ($p) => $p['amount'] > 0));
        if (array_sum(array_column($payouts, 'amount')) !== $sum) {
            throw new Fail('Nilai pengembalian harus '.Audit::rp($sum).'.');
        }
        $j = [];
        foreach ($payouts as $p) {
            if (! in_array($p['method'], ['tunai', 'transfer', 'qris', 'kartu', 'saldo', 'piutang', 'tukar'], true)) {
                throw new Fail('Cara pengembalian tidak dikenal.');
            }
            if (in_array($p['method'], ['saldo', 'piutang'], true)) {
                if (! $o->customer_id) {
                    throw new Fail('Transaksi ini tidak punya pelanggan.');
                }
                Ledger::add($o->customer_id, $p['method'], $p['method'] === 'saldo' ? $p['amount'] : -$p['amount'], "refund|$id", ['ref_type' => 'refund', 'ref_id' => $id]);
            }
            $a = Books::cashAccount($p['method']);
            $j[$a] = ($j[$a] ?? 0) - $p['amount'];
        }
        $incl = ! empty($o->cfg['tax_inclusive']);
        $j['4106'] = $net - ($incl ? $tax : 0);
        $j['4102'] = $service;
        $j['2102'] = $tax;
        $j['4105'] = $round;
        // Barang bernilai persediaan kembali ke stok; sisanya membalik akun modalnya.
        $j['1104'] = $inv;
        $j['5101'] = -$cogs;
        foreach ($other as $acc => $v) {
            $j[$acc] = $v;
        }
        if (! empty($d['shift_id'])) {
            $sh = Shift::find($d['shift_id']);
            if (! $sh || $sh->outlet_id !== $outlet->id) {
                throw new Fail('Shift tidak ditemukan.');
            }
        }
        $r = Refund::create(['id' => $id, 'outlet_id' => $outlet->id, 'order_id' => $o->id, 'shift_id' => $d['shift_id'] ?? null, 'no' => mb_substr((string) ($d['no'] ?? 'R-'.$o->no), 0, 40),
            'items' => array_values($items), 'payouts' => $payouts, 'amount' => $sum, 'net' => $net, 'tax' => $tax, 'service' => $service, 'cogs' => $cogs,
            'reason' => mb_substr($reason, 0, 250), 'user_id' => $actor->id, 'approved_by' => $by->id, 'refunded_at' => $at, 'business_date' => $date]);
        Books::post("refund|$id", $date, "Retur {$o->no}", $j, $outlet->id, 'refund', $id);
        self::unearn($o, $net, "refund|$id");
        $o->refunded += $sum;
        $o->save();
        Audit::log('refund', "Retur {$o->no} ".Audit::rp($sum).": $reason", ['outlet_id' => $outlet->id, 'subject_type' => 'order', 'subject_id' => $o->id,
            'user_id' => $actor->id, 'approver_id' => $by->id, 'warn' => true, 'at' => $at]);
        Hooks::fire('penjualan.refund', ['id' => $id, 'order_no' => $o->no, 'amount' => $sum, 'reason' => $reason]);

        return $r;
    }
}
