<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Refund;
use App\Models\SalesTarget;
use App\Models\Shift;
use App\Models\Stock;
use App\Models\StockBatch;
use App\Models\Supplier;
use App\Models\User;
use App\Support\Ctx;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Semua laporan. $f = ['from','to','outlets'=>[id...]]. Penjualan bersih = nilai barang sesudah diskon dikurangi retur. */
class Reports
{
    public const NAMES = ['ringkasan', 'harian', 'per_jam', 'produk', 'kategori', 'kasir', 'pembayaran', 'kanal', 'outlet', 'pelanggan', 'shift', 'pajak', 'diskon', 'void', 'laba_rugi', 'neraca', 'buku_besar',
        'piutang', 'utang', 'pencairan', 'stok', 'kedaluwarsa', 'perputaran', 'menu', 'waralaba', 'target', 'komisi', 'ulasan', 'dapur', 'meja', 'konsinyasi'];

    private static function sales(array $f)
    {
        return Order::where('orders.status', 'selesai')->whereIn('orders.outlet_id', $f['outlets'])->whereBetween('orders.business_date', [$f['from'], $f['to']]);
    }

    private static function lines(array $f)
    {
        return DB::table('order_items as i')->join('orders as o', 'o.id', '=', 'i.order_id')->where('o.business_id', Ctx::id())->whereNull('o.deleted_at')
            ->where('o.status', 'selesai')->whereIn('o.outlet_id', $f['outlets'])->whereBetween('o.business_date', [$f['from'], $f['to']])->where('i.voided', false);
    }

    private static function refunds(array $f)
    {
        return Refund::whereIn('outlet_id', $f['outlets'])->whereBetween('business_date', [$f['from'], $f['to']]);
    }

    public static function ringkasan(array $f): array
    {
        $a = self::sales($f)->selectRaw('count(*) n, coalesce(sum(gross),0) gross, coalesce(sum(item_discount+order_discount),0) discount, coalesce(sum(net),0) net, coalesce(sum(service),0) service, coalesce(sum(tax),0) tax,
            coalesce(sum(tip),0) tip, coalesce(sum(delivery_fee),0) delivery, coalesce(sum(rounding),0) rounding, coalesce(sum(total),0) total, coalesce(sum(cogs),0) cogs, coalesce(sum(pax),0) pax')->first()->toArray();
        $r = self::refunds($f)->selectRaw('count(*) n, coalesce(sum(amount),0) amount, coalesce(sum(net),0) net, coalesce(sum(tax),0) tax, coalesce(sum(service),0) service, coalesce(sum(cogs),0) cogs')->first()->toArray();
        // Bila pajak sudah termasuk harga, bagian pajaknya bukan pendapatan.
        $inTax = (int) self::sales($f)->where('cfg->tax_inclusive', true)->sum('tax');
        $inRef = (int) Refund::query()->join('orders', 'orders.id', '=', 'refunds.order_id')->whereIn('refunds.outlet_id', $f['outlets'])->whereBetween('refunds.business_date', [$f['from'], $f['to']])
            ->where('orders.cfg->tax_inclusive', true)->sum('refunds.tax');
        $net = $a['net'] - $inTax - ($r['net'] - $inRef);
        $cogs = $a['cogs'] - $r['cogs'];

        return array_map('intval', $a) + ['refund_count' => (int) $r['n'], 'refund' => (int) $r['amount'], 'net_sales' => $net, 'net_tax' => $a['tax'] - $r['tax'], 'net_cogs' => $cogs, 'margin' => $net - $cogs,
            'margin_bp' => $net > 0 ? intdiv(($net - $cogs) * 10000, $net) : 0, 'average' => $a['n'] ? intdiv($a['total'], $a['n']) : 0,
            'items' => (int) self::lines($f)->sum('i.qty_m'), 'open' => Order::where('status', 'buka')->whereIn('outlet_id', $f['outlets'])->count(),
            'void_count' => Order::where('status', 'void')->whereIn('outlet_id', $f['outlets'])->whereBetween('business_date', [$f['from'], $f['to']])->count()];
    }

    public static function harian(array $f): array
    {
        $s = self::sales($f)->selectRaw('business_date d, count(*) n, sum(net) net, sum(total) total, sum(cogs) cogs')->groupBy('business_date')->toBase()->get()->keyBy(fn ($x) => substr($x->d, 0, 10));
        $r = self::refunds($f)->selectRaw('business_date d, sum(amount) amount')->groupBy('business_date')->toBase()->get()->keyBy(fn ($x) => substr($x->d, 0, 10));
        $out = [];
        for ($d = CarbonImmutable::parse($f['from']), $i = 0; $d->toDateString() <= $f['to'] && $i < 400; $d = $d->addDay(), $i++) {
            $k = $d->toDateString();
            $out[] = ['date' => $k, 'n' => (int) ($s[$k]->n ?? 0), 'net' => (int) ($s[$k]->net ?? 0), 'total' => (int) ($s[$k]->total ?? 0), 'cogs' => (int) ($s[$k]->cogs ?? 0), 'refund' => (int) ($r[$k]->amount ?? 0)];
        }

        return $out;
    }

    public static function per_jam(array $f): array
    {
        $r = self::sales($f)->selectRaw('sold_hour h, count(*) n, sum(total) total')->groupBy('sold_hour')->toBase()->get()->keyBy('h');

        return array_map(fn ($h) => ['hour' => $h, 'n' => (int) ($r[$h]->n ?? 0), 'total' => (int) ($r[$h]->total ?? 0)], range(0, 23));
    }

    public static function produk(array $f): array
    {
        $rows = self::lines($f)->selectRaw('i.product_id, max(i.name) name, sum(i.qty_m * i.factor_m / 1000) qty_m, sum(i.refunded_m * i.factor_m / 1000) refunded_m, sum(i.gross) gross, sum(i.item_discount+i.order_discount) discount, sum(i.net) net, sum(i.cogs) cogs, sum(i.refunded_amount) refund')
            ->groupBy('i.product_id')->orderByDesc('net')->get();

        return $rows->map(fn ($r) => ['product_id' => $r->product_id, 'name' => $r->name, 'qty_m' => (int) $r->qty_m, 'refunded_m' => (int) $r->refunded_m, 'gross' => (int) $r->gross, 'discount' => (int) $r->discount, 'net' => (int) $r->net,
            'cogs' => (int) $r->cogs, 'margin' => (int) $r->net - (int) $r->cogs, 'refund' => (int) $r->refund])->all();
    }

    public static function kategori(array $f): array
    {
        $names = Category::withTrashed()->pluck('name', 'id');

        return self::lines($f)->selectRaw('i.category_id, sum(i.qty_m) qty_m, sum(i.net) net, sum(i.cogs) cogs')->groupBy('i.category_id')->orderByDesc('net')->get()
            ->map(fn ($r) => ['name' => $names[$r->category_id] ?? 'Tanpa kategori', 'qty_m' => (int) $r->qty_m, 'net' => (int) $r->net, 'margin' => (int) $r->net - (int) $r->cogs])->all();
    }

    public static function kasir(array $f): array
    {
        $names = User::withTrashed()->pluck('name', 'id');
        $voids = Order::where('status', 'void')->whereIn('outlet_id', $f['outlets'])->whereBetween('business_date', [$f['from'], $f['to']])->selectRaw('cashier_id, count(*) n')->groupBy('cashier_id')->pluck('n', 'cashier_id');

        return self::sales($f)->selectRaw('cashier_id, count(*) n, sum(net) net, sum(total) total, sum(item_discount+order_discount) discount')->groupBy('cashier_id')->orderByDesc('net')->toBase()->get()
            ->map(fn ($r) => ['name' => $names[$r->cashier_id] ?? '-', 'n' => (int) $r->n, 'net' => (int) $r->net, 'total' => (int) $r->total, 'discount' => (int) $r->discount, 'average' => $r->n ? intdiv((int) $r->total, (int) $r->n) : 0, 'voids' => (int) ($voids[$r->cashier_id] ?? 0)])->all();
    }

    private static function pays(array $f)
    {
        return Payment::whereIn('outlet_id', $f['outlets'])->whereBetween('business_date', [$f['from'], $f['to']])->where('reversed', false);
    }

    public static function pembayaran(array $f): array
    {
        return self::pays($f)->selectRaw('method, count(*) n, sum(amount) amount, sum(fee) fee')->groupBy('method')->orderByDesc('amount')->toBase()->get()
            ->map(fn ($r) => ['method' => $r->method, 'n' => (int) $r->n, 'amount' => (int) $r->amount, 'fee' => (int) $r->fee])->all();
    }

    public static function pencairan(array $f): array
    {
        return self::pays($f)->whereNotIn('method', ['tunai', 'tempo', 'tukar', 'saldo', 'kartu_hadiah'])
            ->selectRaw('business_date d, method, count(*) n, sum(amount) amount, sum(fee) fee, sum(case when verified = 1 then amount else 0 end) verified')->groupBy('business_date', 'method')->orderBy('business_date')->toBase()->get()
            ->map(fn ($r) => ['date' => substr($r->d, 0, 10), 'method' => $r->method, 'n' => (int) $r->n, 'amount' => (int) $r->amount, 'fee' => (int) $r->fee, 'net' => (int) $r->amount - (int) $r->fee, 'verified' => (int) $r->verified])->all();
    }

    public static function kanal(array $f): array
    {
        return self::sales($f)->selectRaw('channel, count(*) n, sum(total) total, sum(channel_fee) fee, sum(cogs) cogs')->groupBy('channel')->orderByDesc('total')->toBase()->get()
            ->map(fn ($r) => ['channel' => $r->channel, 'n' => (int) $r->n, 'total' => (int) $r->total, 'fee' => (int) $r->fee, 'net' => (int) $r->total - (int) $r->fee])->all();
    }

    public static function outlet(array $f): array
    {
        return Outlet::whereIn('id', $f['outlets'])->get()->map(function ($o) use ($f) {
            $r = self::ringkasan(['outlets' => [$o->id]] + $f);

            return ['name' => $o->name, 'n' => $r['n'], 'net' => $r['net_sales'], 'total' => $r['total'], 'margin' => $r['margin'], 'average' => $r['average'], 'refund' => $r['refund']];
        })->sortByDesc('net')->values()->all();
    }

    public static function waralaba(array $f): array
    {
        return Outlet::whereIn('id', $f['outlets'])->where('is_franchise', true)->get()->map(function ($o) use ($f) {
            $net = self::ringkasan(['outlets' => [$o->id]] + $f)['net_sales'];

            return ['name' => $o->name, 'net' => $net, 'royalty_bp' => $o->royalty_bp, 'royalty' => Cart::mulDiv(max(0, $net), $o->royalty_bp, 10000)];
        })->all();
    }

    public static function pelanggan(array $f): array
    {
        $names = Customer::withTrashed()->get(['id', 'name', 'phone', 'points', 'debt'])->keyBy('id');

        return self::sales($f)->whereNotNull('customer_id')->selectRaw('customer_id, count(*) n, sum(total) total, max(business_date) last')->groupBy('customer_id')->orderByDesc('total')->limit(200)->toBase()->get()
            ->map(fn ($r) => ['name' => $names[$r->customer_id]->name ?? '-', 'phone' => $names[$r->customer_id]->phone ?? null, 'n' => (int) $r->n, 'total' => (int) $r->total, 'last' => substr($r->last, 0, 10), 'points' => $names[$r->customer_id]->points ?? 0])->all();
    }

    public static function shift(array $f): array
    {
        $names = User::withTrashed()->pluck('name', 'id');
        $tz = Settings::for()['timezone'];

        return Shift::whereIn('outlet_id', $f['outlets'])->whereBetween('opened_at', [CarbonImmutable::parse($f['from'], $tz)->utc(), CarbonImmutable::parse($f['to'], $tz)->endOfDay()->utc()])->orderByDesc('opened_at')->limit(300)->get()
            ->map(fn ($s) => ['id' => $s->id, 'user' => $names[$s->user_id] ?? '-', 'opened_at' => $s->opened_at->toIso8601ZuluString(), 'closed_at' => $s->closed_at?->toIso8601ZuluString(), 'opening_cash' => $s->opening_cash, 'expected' => $s->expected_cash,
                'counted' => $s->counted_cash, 'difference' => $s->difference, 'note' => $s->note] + ['summary' => $s->summary ?? ShiftService::summary($s)])->all();
    }

    public static function pajak(array $f): array
    {
        $r = self::refunds($f)->selectRaw('business_date d, sum(tax) tax, sum(net) net, sum(service) service')->groupBy('business_date')->toBase()->get()->keyBy(fn ($x) => substr($x->d, 0, 10));
        $s = self::sales($f)->selectRaw('business_date d, sum(net) net, sum(service) service, sum(tax) tax, sum(case when tax > 0 then 1 else 0 end) n')->groupBy('business_date')->orderBy('business_date')->toBase()->get();

        return $s->map(fn ($x) => ['date' => $k = substr($x->d, 0, 10), 'n' => (int) $x->n, 'base' => (int) $x->net + (int) $x->service - (int) ($r[$k]->net ?? 0) - (int) ($r[$k]->service ?? 0), 'tax' => (int) $x->tax, 'refund_tax' => (int) ($r[$k]->tax ?? 0), 'due' => (int) $x->tax - (int) ($r[$k]->tax ?? 0)])->all();
    }

    public static function diskon(array $f): array
    {
        $names = User::withTrashed()->pluck('name', 'id');
        $promo = \App\Models\Promo::withTrashed()->pluck('name', 'id');
        $out = self::lines($f)->where('i.promo_amount', '>', 0)->selectRaw('i.promo_id, count(distinct o.id) n, sum(i.promo_amount) amount')->groupBy('i.promo_id')->get()
            ->map(fn ($r) => ['name' => 'Promo '.($promo[$r->promo_id] ?? '?'), 'n' => (int) $r->n, 'amount' => (int) $r->amount])->all();
        foreach (self::sales($f)->where('voucher_amount', '>', 0)->selectRaw('voucher_code c, count(*) n, sum(voucher_amount) amount')->groupBy('voucher_code')->toBase()->get() as $r) {
            $out[] = ['name' => "Voucher {$r->c}", 'n' => (int) $r->n, 'amount' => (int) $r->amount];
        }
        foreach (self::sales($f)->selectRaw('cashier_id c, sum(case when order_discount > voucher_amount + points_amount then 1 else 0 end) n, sum(order_discount - voucher_amount - points_amount) amount')->groupBy('cashier_id')->toBase()->get() as $r) {
            if ($r->amount > 0) {
                $out[] = ['name' => 'Diskon oleh '.($names[$r->c] ?? '?'), 'n' => (int) $r->n, 'amount' => (int) $r->amount];
            }
        }

        return $out;
    }

    public static function void(array $f): array
    {
        $names = User::withTrashed()->pluck('name', 'id');
        $v = Order::whereIn('status', ['void', 'batal'])->whereIn('outlet_id', $f['outlets'])->where(fn ($q) => $q->whereBetween('business_date', [$f['from'], $f['to']])->orWhere(fn ($w) => $w->whereNull('business_date')->whereBetween('opened_at', [$f['from'], $f['to'].' 23:59:59'])))
            ->orderByDesc('updated_at')->limit(300)->get()->map(fn ($o) => ['no' => $o->no, 'kind' => $o->status, 'amount' => $o->total, 'reason' => $o->void_reason, 'by' => $names[$o->cashier_id] ?? '-', 'approved' => $names[$o->voided_by] ?? '-', 'at' => $o->updated_at->toIso8601ZuluString()]);
        $r = self::refunds($f)->orderByDesc('refunded_at')->limit(300)->get()->map(fn ($o) => ['no' => $o->no, 'kind' => 'refund', 'amount' => $o->amount, 'reason' => $o->reason, 'by' => $names[$o->user_id] ?? '-', 'approved' => $names[$o->approved_by] ?? '-', 'at' => $o->refunded_at->toIso8601ZuluString()]);

        return $v->concat($r)->sortByDesc('at')->values()->all();
    }

    // ------------------------------------------------------------------ keuangan

    /** Saldo akun (debit - kredit). */
    private static function balances(?string $from, string $to, ?array $outlets = null): array
    {
        return DB::table('journal_lines as l')->join('journals as j', 'j.id', '=', 'l.journal_id')->where('j.business_id', Ctx::id())->where('j.date', '<=', $to)
            ->when($from, fn ($q) => $q->where('j.date', '>=', $from))->when($outlets, fn ($q) => $q->where(fn ($w) => $w->whereIn('j.outlet_id', $outlets)->orWhereNull('j.outlet_id')))
            ->selectRaw('l.account_id a, sum(l.debit) - sum(l.credit) v')->groupBy('l.account_id')->pluck('v', 'a')->map(fn ($v) => (int) $v)->all();
    }

    public static function laba_rugi(array $f): array
    {
        $b = self::balances($f['from'], $f['to'], $f['outlets']);
        $rows = Account::whereIn('type', ['pendapatan', 'beban'])->orderBy('code')->get()->map(fn ($a) => ['code' => $a->code, 'name' => $a->name, 'type' => $a->type, 'amount' => $a->type === 'pendapatan' ? -($b[$a->id] ?? 0) : ($b[$a->id] ?? 0)])->filter(fn ($r) => $r['amount'] !== 0)->values();
        $rev = $rows->where('type', 'pendapatan')->sum('amount');
        $cogs = $rows->where('code', '5101')->sum('amount');
        $exp = $rows->where('type', 'beban')->sum('amount') - $cogs;

        return ['rows' => $rows->all(), 'revenue' => $rev, 'cogs' => $cogs, 'gross_profit' => $rev - $cogs, 'expenses' => $exp, 'net_profit' => $rev - $cogs - $exp];
    }

    public static function neraca(array $f): array
    {
        $b = self::balances(null, $f['to']);
        $acc = Account::orderBy('code')->get();
        $pl = $acc->whereIn('type', ['pendapatan', 'beban'])->sum(fn ($a) => -($b[$a->id] ?? 0));
        $pick = fn ($t, $sign) => $acc->where('type', $t)->map(fn ($a) => ['code' => $a->code, 'name' => $a->name, 'amount' => $sign * ($b[$a->id] ?? 0)])->filter(fn ($r) => $r['amount'] !== 0)->values()->all();
        $as = $pick('aset', 1);
        $li = $pick('utang', -1);
        $eq = $pick('modal', -1);
        if ($pl !== 0) {
            $eq[] = ['code' => '3999', 'name' => 'Laba sampai tanggal ini', 'amount' => $pl];
        }
        $sum = fn ($r) => array_sum(array_column($r, 'amount'));

        return ['assets' => $as, 'liabilities' => $li, 'equity' => $eq, 'total_assets' => $sum($as), 'total_liabilities' => $sum($li), 'total_equity' => $sum($eq), 'balanced' => $sum($as) === $sum($li) + $sum($eq)];
    }

    public static function buku_besar(array $f): array
    {
        return \App\Models\Journal::with('lines.account')->whereBetween('date', [$f['from'], $f['to']])->orderByDesc('date')->orderByDesc('id')->limit(500)->get()
            ->map(fn ($j) => ['id' => $j->id, 'date' => $j->date->toDateString(), 'memo' => $j->memo, 'lines' => $j->lines->map(fn ($l) => ['code' => $l->account->code, 'name' => $l->account->name, 'debit' => $l->debit, 'credit' => $l->credit])->all()])->all();
    }

    public static function piutang(array $f): array
    {
        return Customer::where('debt', '>', 0)->orderByDesc('debt')->get()->map(function ($c) {
            // Pembayaran menutup kasbon paling lama dulu, sisanya dilihat umurnya.
            $rows = \App\Models\LedgerEntry::where('customer_id', $c->id)->where('kind', 'piutang')->orderBy('created_at')->orderBy('id')->get();
            $paid = -$rows->where('amount', '<', 0)->sum('amount');
            $old = null;
            $due = 0;
            foreach ($rows->where('amount', '>', 0) as $r) {
                $left = $r->amount - min($paid, $r->amount);
                $paid -= min($paid, $r->amount);
                if ($left > 0) {
                    $old ??= $r->created_at;
                    if ($r->due_date && $r->due_date->isPast()) {
                        $due += $left;
                    }
                }
            }

            return ['id' => $c->id, 'name' => $c->name, 'phone' => $c->phone, 'debt' => $c->debt, 'limit' => $c->credit_limit, 'days' => $old ? (int) $old->diffInDays(now()) : 0, 'overdue' => $due];
        })->all();
    }

    public static function utang(array $f): array
    {
        $names = Supplier::withTrashed()->pluck('name', 'id');

        return Purchase::whereColumn('paid', '<', 'received_value')->orderBy('due_date')->get()
            ->map(fn ($p) => ['id' => $p->id, 'no' => $p->no, 'supplier' => $names[$p->supplier_id] ?? 'Tanpa pemasok', 'date' => $p->date->toDateString(), 'due_date' => $p->due_date?->toDateString(), 'total' => $p->received_value, 'left' => $p->received_value - $p->paid, 'overdue' => (bool) $p->due_date?->isPast()])->all();
    }

    // ------------------------------------------------------------------ stok

    public static function stok(array $f): array
    {
        $out = Outlet::whereIn('id', $f['outlets'])->pluck('name', 'id');

        return Stock::whereIn('stocks.outlet_id', $f['outlets'])->join('products', 'products.id', '=', 'stocks.product_id')->whereNull('products.deleted_at')->where('products.track_stock', true)
            ->orderBy('products.name')->get(['stocks.*', 'products.name', 'products.variant_name', 'products.unit', 'products.min_stock_m', 'products.price'])
            ->map(fn ($s) => ['product_id' => $s->product_id, 'name' => $s->name.($s->variant_name ? " - {$s->variant_name}" : ''), 'outlet' => $out[$s->outlet_id] ?? '-', 'outlet_id' => $s->outlet_id, 'qty_m' => $s->qty_m, 'min_m' => $s->min_stock_m, 'unit' => $s->unit,
                'avg_cost' => $s->avg_cost, 'value' => ($s->qty_m < 0 ? -1 : 1) * Cart::mulDiv($s->avg_cost, abs($s->qty_m), 1000), 'low' => $s->min_stock_m > 0 && $s->qty_m <= $s->min_stock_m])->all();
    }

    public static function kedaluwarsa(array $f): array
    {
        $names = Product::withTrashed()->pluck('name', 'id');
        $out = Outlet::pluck('name', 'id');

        return StockBatch::whereIn('outlet_id', $f['outlets'])->where('qty_m', '>', 0)->whereNotNull('expires_on')->where('expires_on', '<=', now()->addDays(90)->toDateString())->orderBy('expires_on')->get()
            ->map(fn ($b) => ['name' => $names[$b->product_id] ?? '-', 'outlet' => $out[$b->outlet_id] ?? '-', 'batch' => $b->batch_no, 'expires_on' => $b->expires_on->toDateString(), 'days' => (int) now()->startOfDay()->diffInDays($b->expires_on, false), 'qty_m' => $b->qty_m])->all();
    }

    public static function perputaran(array $f): array
    {
        $days = max(1, (int) CarbonImmutable::parse($f['from'])->diffInDays($f['to']) + 1);
        $sold = DB::table('stock_movements')->where('business_id', Ctx::id())->whereIn('outlet_id', $f['outlets'])->whereIn('type', ['jual', 'retur', 'pakai'])->whereBetween('moved_at', [$f['from'], $f['to'].' 23:59:59'])
            ->selectRaw('product_id, -sum(qty_m) q, max(moved_at) last')->groupBy('product_id')->get()->keyBy('product_id');
        $rows = collect(self::stok($f))->groupBy('product_id')->map(function ($g, $id) use ($sold, $days) {
            $q = (int) ($sold[$id]->q ?? 0);
            $have = $g->sum('qty_m');

            return ['name' => $g[0]['name'], 'qty_m' => $have, 'value' => $g->sum('value'), 'sold_m' => $q, 'days_left' => $q > 0 ? (int) floor(max(0, $have) * $days / $q) : null];
        });

        return $rows->sortByDesc(fn ($r) => $r['days_left'] ?? 99999)->values()->all();
    }

    /** Laku dan untung tiap menu dibanding rata-rata: bintang, andalan, teka-teki, beban. */
    public static function menu(array $f): array
    {
        $p = collect(self::produk($f))->filter(fn ($r) => $r['qty_m'] > 0);
        if ($p->isEmpty()) {
            return [];
        }
        $q = $p->avg('qty_m') * 0.7;
        $m = $p->sum('margin') / $p->sum('qty_m') * 1000;

        return $p->map(function ($r) use ($q, $m) {
            $u = $r['margin'] / $r['qty_m'] * 1000;
            $laku = $r['qty_m'] >= $q;
            $untung = $u >= $m;

            return ['name' => $r['name'], 'qty_m' => $r['qty_m'], 'unit_margin' => (int) round($u), 'margin' => $r['margin'], 'class' => $laku ? ($untung ? 'Bintang' : 'Andalan') : ($untung ? 'Teka-teki' : 'Beban'),
                'advice' => $laku ? ($untung ? 'Jaga mutu dan stoknya' : 'Naikkan harga sedikit atau tekan modalnya') : ($untung ? 'Promosikan, taruh di tempat yang mudah terlihat' : 'Pertimbangkan dihapus dari menu')];
        })->sortByDesc('margin')->values()->all();
    }

    public static function konsinyasi(array $f): array
    {
        $sup = Supplier::withTrashed()->pluck('name', 'id');
        $prod = Product::withTrashed()->whereNotNull('consignor_id')->get(['id', 'consignor_id'])->keyBy('id');

        $sum = fn ($q) => $q->whereIn('i.product_id', $prod->keys())->selectRaw('i.product_id, sum(i.qty_m - i.refunded_m) q, sum(i.net) net, sum(case when i.qty_m > 0 then i.cogs * (i.qty_m - i.refunded_m) / i.qty_m else 0 end) cogs')->groupBy('i.product_id')->get()
            ->groupBy(fn ($r) => $prod[$r->product_id]->consignor_id);
        // Sisa hak penitip dihitung sejak awal, bukan hanya di rentang tanggal laporan.
        $all = $sum(self::lines(['from' => '2000-01-01'] + $f));
        $paid = DB::table('journals as j')->join('journal_lines as l', 'l.journal_id', '=', 'j.id')->join('accounts as a', 'a.id', '=', 'l.account_id')->where('j.business_id', Ctx::id())->where('j.ref_type', 'titipan')->where('a.code', '2109')
            ->groupBy('j.ref_id')->selectRaw('j.ref_id, sum(l.debit) s')->pluck('s', 'ref_id');
        $now = $sum(self::lines($f));

        return $all->map(fn ($g, $id) => ['supplier_id' => $id, 'name' => $sup[$id] ?? '-', 'qty_m' => (int) ($now[$id] ?? collect())->sum('q'), 'net' => (int) ($now[$id] ?? collect())->sum('net'), 'owed' => (int) $g->sum('cogs'), 'paid' => (int) ($paid[$id] ?? 0), 'left' => (int) $g->sum('cogs') - (int) ($paid[$id] ?? 0)])->values()->all();
    }

    // ------------------------------------------------------------------ lain

    public static function target(array $f): array
    {
        $period = substr($f['to'], 0, 7);
        $r = ['from' => "$period-01", 'to' => CarbonImmutable::parse("$period-01")->endOfMonth()->toDateString()];
        $o = Outlet::pluck('name', 'id');
        $u = User::withTrashed()->pluck('name', 'id');

        return SalesTarget::where('period', $period)->get()->map(function ($t) use ($r, $o, $u, $f) {
            $q = self::sales(['outlets' => $t->outlet_id ? [$t->outlet_id] : $f['outlets']] + $r);
            if ($t->user_id) {
                $q->where('cashier_id', $t->user_id);
            }
            $got = (int) $q->sum('net');

            return ['id' => $t->id, 'name' => $t->user_id ? ($u[$t->user_id] ?? '-') : ($o[$t->outlet_id] ?? 'Semua outlet'), 'period' => $t->period, 'target' => $t->amount, 'actual' => $got, 'percent' => $t->amount > 0 ? round($got * 100 / $t->amount, 1) : 0];
        })->all();
    }

    public static function komisi(array $f): array
    {
        return StaffService::commissions($f['from'], $f['to']);
    }

    public static function ulasan(array $f): array
    {
        return \App\Models\Feedback::whereIn('outlet_id', $f['outlets'])->whereBetween('created_at', [$f['from'], $f['to'].' 23:59:59'])->latest()->limit(300)->get()
            ->map(fn ($x) => ['score' => $x->score, 'comment' => $x->comment, 'at' => $x->created_at->toIso8601ZuluString(), 'order' => Order::whereKey($x->order_id)->value('no')])->all();
    }

    /** Lama masak per stasiun. */
    public static function dapur(array $f): array
    {
        $st = \App\Models\Station::withTrashed()->get()->keyBy('id');
        $rows = self::lines($f)->whereNotNull('i.sent_at')->whereNotNull('i.ready_at')->get(['i.station_id', 'i.sent_at', 'i.ready_at']);

        return $rows->groupBy('station_id')->map(function ($g, $id) use ($st) {
            $m = $g->map(fn ($r) => max(0, strtotime($r->ready_at) - strtotime($r->sent_at)) / 60);
            $lim = $st[$id]->late_minutes ?? 15;

            return ['name' => $st[$id]->name ?? 'Dapur', 'n' => $g->count(), 'average_min' => round($m->avg(), 1), 'longest_min' => round($m->max(), 1), 'late' => $m->filter(fn ($x) => $x > $lim)->count()];
        })->values()->all();
    }

    public static function meja(array $f): array
    {
        $t = \App\Models\DiningTable::withTrashed()->pluck('name', 'id');

        return self::sales($f)->whereNotNull('table_id')->get(['table_id', 'opened_at', 'sold_at', 'total', 'pax'])->groupBy('table_id')
            ->map(fn ($g, $id) => ['name' => $t[$id] ?? '-', 'n' => $g->count(), 'pax' => $g->sum('pax'), 'total' => $g->sum('total'), 'per_pax' => $g->sum('pax') ? intdiv($g->sum('total'), $g->sum('pax')) : 0, 'minutes' => (int) round($g->avg(fn ($o) => $o->opened_at->diffInMinutes($o->sold_at)))])->sortByDesc('total')->values()->all();
    }

    // ------------------------------------------------------------------ perkiraan dan saran

    /** Perkiraan per hari dalam minggu (rata-rata berbobot 8 minggu) dan saran belanja. */
    public static function forecast(array $f, int $days = 7): array
    {
        $today = Settings::today();
        $from = CarbonImmutable::parse($today)->subDays(56)->toDateString();
        $hist = self::harian(['from' => $from, 'to' => CarbonImmutable::parse($today)->subDay()->toDateString()] + $f);
        $first = collect($hist)->first(fn ($h) => $h['n'] > 0)['date'] ?? null;
        $by = [];
        foreach ($hist as $h) {
            if ($first === null || $h['date'] < $first) {
                continue;
            }
            $age = intdiv((int) CarbonImmutable::parse($h['date'])->diffInDays($today), 7);
            $by[CarbonImmutable::parse($h['date'])->dayOfWeek][] = [$h['net'], 0.8 ** $age];
        }
        $avg = fn ($x) => $x ? array_sum(array_map(fn ($p) => $p[0] * $p[1], $x)) / array_sum(array_column($x, 1)) : 0;
        $all = $avg(array_merge([], ...array_values($by)));
        $out = [];
        for ($i = 0; $i < $days; $i++) {
            $d = CarbonImmutable::parse($today)->addDays($i);
            $out[] = ['date' => $d->toDateString(), 'net' => (int) round(isset($by[$d->dayOfWeek]) ? $avg($by[$d->dayOfWeek]) : $all)];
        }
        $n = $first ? max(1, min(28, (int) CarbonImmutable::parse($first)->diffInDays($today))) : 0;
        $buy = [];
        if ($n >= 3) {
            $use = DB::table('stock_movements')->where('business_id', Ctx::id())->whereIn('outlet_id', $f['outlets'])->whereIn('type', ['jual', 'retur', 'pakai'])->where('moved_at', '>=', now()->subDays($n))
                ->selectRaw('product_id, outlet_id, -sum(qty_m) q')->groupBy('product_id', 'outlet_id')->get()->keyBy(fn ($r) => $r->product_id.$r->outlet_id);
            foreach (self::stok($f) as $s) {
                $day = max(0, (int) ($use[$s['product_id'].$s['outlet_id']]->q ?? 0)) / $n;
                $need = (int) ceil(max(0, $day * 14 + $s['min_m'] - $s['qty_m']) / 1000) * 1000;
                if ($need > 0 && ($s['low'] || ($day > 0 && $s['qty_m'] / $day < 7))) {
                    $buy[] = ['product_id' => $s['product_id'], 'outlet_id' => $s['outlet_id'], 'name' => $s['name'], 'outlet' => $s['outlet'], 'qty_m' => $s['qty_m'], 'per_day_m' => (int) round($day), 'days_left' => $day > 0 ? max(0, (int) floor($s['qty_m'] / $day)) : null, 'suggest_m' => $need, 'unit' => $s['unit'], 'cost' => $s['avg_cost']];
                }
            }
        }

        return ['history_days' => $n, 'days' => $out, 'buy' => $buy];
    }

    /** Saran dalam kalimat biasa. Dihitung dari data toko sendiri, tidak dikirim ke mana pun. */
    public static function insights(array $f): array
    {
        $rp = fn ($n) => \App\Support\Audit::rp((int) $n);
        $today = CarbonImmutable::parse(Settings::today());
        $cur = ['from' => $today->subDays(7)->toDateString(), 'to' => $today->subDay()->toDateString()] + $f;
        $prev = ['from' => $today->subDays(14)->toDateString(), 'to' => $today->subDays(8)->toDateString()] + $f;
        $a = self::ringkasan($cur);
        $b = self::ringkasan($prev);
        $out = [];
        $add = function (string $level, string $title, string $text, ?string $link = null) use (&$out) {
            $out[] = compact('level', 'title', 'text', 'link');
        };
        if ($b['net_sales'] > 0 && $a['net_sales'] >= 0) {
            $d = round(($a['net_sales'] - $b['net_sales']) * 100 / $b['net_sales']);
            if (abs($d) >= 10) {
                $why = $a['n'] < $b['n'] * 0.95 ? 'Jumlah transaksinya berkurang' : ($a['n'] > $b['n'] * 1.05 ? 'Jumlah transaksinya bertambah' : ($a['average'] < $b['average'] ? 'Belanja per transaksi mengecil' : 'Belanja per transaksi membesar'));
                $add($d < 0 ? 'awas' : 'bagus', 'Penjualan 7 hari '.($d < 0 ? 'turun' : 'naik').' '.abs($d).'%', "$why. Minggu ini {$rp($a['net_sales'])}, minggu sebelumnya {$rp($b['net_sales'])}.", '/laporan');
            }
        }
        $pnow = collect(self::produk($cur))->keyBy('product_id');
        foreach (collect(self::produk($prev))->sortByDesc('net')->take(10) as $r) {
            $n = $pnow[$r['product_id']]['net'] ?? 0;
            if ($r['net'] >= 100000 && $n < $r['net'] * 0.5) {
                $add('awas', "{$r['name']} turun tajam", "Minggu lalu {$rp($r['net'])}, minggu ini {$rp($n)}. Cek stok, mutu, atau letaknya.");
            }
        }
        $loss = $pnow->filter(fn ($r) => $r['margin'] < 0 && $r['net'] > 0)->take(5);
        if ($loss->isNotEmpty()) {
            $add('awas', $loss->count().' barang dijual rugi', $loss->pluck('name')->join(', ').'. Modalnya lebih besar dari harga jual sesudah diskon.', '/produk');
        }
        $fc = self::forecast($f);
        $soon = collect($fc['buy'])->filter(fn ($x) => $x['days_left'] !== null && $x['days_left'] <= 3);
        if ($soon->isNotEmpty()) {
            $add('awas', $soon->count().' barang habis dalam 3 hari', $soon->take(5)->pluck('name')->join(', ').'.', '/stok/saran');
        }
        $exp = collect(self::kedaluwarsa($f))->where('days', '<=', 14);
        if ($exp->isNotEmpty()) {
            $add('awas', $exp->count().' batch mendekati kedaluwarsa', $exp->take(5)->map(fn ($x) => $x['name'].' ('.($x['days'] < 0 ? 'sudah lewat' : $x['days'].' hari').')')->join(', ').'. Pertimbangkan promo.', '/laporan/kedaluwarsa');
        }
        $dead = collect(self::perputaran(['from' => $today->subDays(30)->toDateString(), 'to' => $today->toDateString()] + $f))->filter(fn ($r) => $r['sold_m'] <= 0 && $r['value'] > 0);
        if ($dead->isNotEmpty()) {
            $add('info', 'Stok diam '.$rp($dead->sum('value')), $dead->count().' barang tidak terjual 30 hari terakhir: '.$dead->sortByDesc('value')->take(4)->pluck('name')->join(', ').'.', '/laporan/perputaran');
        }
        $h = collect(self::per_jam($cur))->where('n', '>', 0);
        if ($h->count() >= 5) {
            $top = $h->sortByDesc('total')->first();
            $low = $h->sortBy('total')->first();
            $add('info', sprintf('Jam tersibuk %02d.00', $top['hour']), sprintf('Paling sepi jam %02d.00. Jam sepi cocok untuk promo jam tertentu.', $low['hour']), '/promo');
        }
        // Pola yang patut dilihat: orang dengan void/refund jauh di atas rekan-rekannya.
        $k = collect(self::kasir($cur));
        $tot = $k->sum('voids');
        foreach ($k as $r) {
            if ($r['voids'] >= 3 && $k->count() > 1 && $r['voids'] > ($tot - $r['voids']) / max(1, $k->count() - 1) * 2) {
                $add('awas', "{$r['name']} melakukan {$r['voids']} void", 'Jauh di atas rekan lain minggu ini. Bisa saja wajar, lihat alasannya di catatan aktivitas.', '/aktivitas');
            }
        }
        $sh = Shift::whereIn('outlet_id', $f['outlets'])->where('closed_at', '>=', now()->subDays(7))->where('difference', '<', 0)->sum('difference');
        if ($sh <= -10000) {
            $add('awas', 'Kas kurang '.$rp(-$sh), 'Total kekurangan kas saat tutup shift dalam 7 hari.', '/laporan/shift');
        }
        $od = collect(self::piutang($f))->where('overdue', '>', 0);
        if ($od->isNotEmpty()) {
            $add('awas', 'Piutang jatuh tempo '.$rp($od->sum('overdue')), $od->count().' pelanggan: '.$od->take(4)->pluck('name')->join(', ').'.', '/pelanggan/piutang');
        }
        $away = Customer::where('visits', '>=', 3)->where('last_visit_at', '<', now()->subDays(45))->count();
        if ($away > 0) {
            $add('info', "$away pelanggan lama belum kembali", 'Pernah datang 3 kali atau lebih, tetapi tidak dalam 45 hari terakhir.', '/pelanggan');
        }

        return $out;
    }
}
