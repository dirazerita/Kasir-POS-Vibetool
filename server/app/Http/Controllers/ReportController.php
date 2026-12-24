<?php

namespace App\Http\Controllers;

use App\Models\Outlet;
use App\Services\Reports;
use App\Support\Ctx;
use App\Support\Fail;
use App\Support\Perm;
use App\Support\Settings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ReportController
{
    public static function filter(Request $r): array
    {
        $allow = Ctx::$user->outlets();
        $o = $r->query('outlet');
        if ($o && ! in_array($o, $allow, true)) {
            throw new Fail('Anda tidak punya akses ke outlet itu.', 403);
        }
        $today = Settings::today();
        $d = fn ($k) => preg_match('/^\d{4}-\d\d-\d\d$/', (string) $r->query($k)) ? $r->query($k) : $today;

        return ['from' => $d('from'), 'to' => $d('to'), 'outlets' => $o ? [$o] : $allow];
    }

    public function show(Request $r, string $name)
    {
        in_array($name, Reports::NAMES, true) || throw new Fail('Laporan tidak dikenal.', 404);
        match (true) {
            in_array($name, ['laba_rugi', 'neraca', 'buku_besar', 'utang'], true) => Perm::need('keuangan'),
            $name === 'piutang' => Perm::need('keuangan', 'pelanggan.piutang', 'laporan'),
            in_array($name, ['stok', 'kedaluwarsa', 'perputaran'], true) => Perm::need('stok.lihat', 'laporan'),
            $name === 'komisi' => Perm::need('karyawan.gaji'),
            default => Perm::need('laporan'),
        };
        $data = Reports::$name(self::filter($r));

        return Ctx::$user->can_do('produk.modal') ? $data : self::strip($data);
    }

    /** Tanpa hak melihat modal, angka modal dan laba dihapus dari laporan mana pun. */
    private static function strip(array $d): array
    {
        foreach (['cogs', 'margin', 'net_cogs', 'margin_bp', 'avg_cost', 'value', 'unit_margin', 'cost'] as $k) {
            unset($d[$k]);
        }

        return array_map(fn ($v) => is_array($v) ? self::strip($v) : $v, $d);
    }

    public function dashboard(Request $r)
    {
        Perm::need('laporan');
        $f = self::filter($r);
        $t = \Carbon\CarbonImmutable::parse(Settings::today());
        $o = ['outlets' => $f['outlets']];
        $day = $t->toDateString();
        $d = [
            'today' => Reports::ringkasan(['from' => $day, 'to' => $day] + $o), 'yesterday' => Reports::ringkasan(['from' => $t->subDay()->toDateString(), 'to' => $t->subDay()->toDateString()] + $o),
            'days' => Reports::harian(['from' => $t->subDays(13)->toDateString(), 'to' => $day] + $o), 'hours' => Reports::per_jam(['from' => $day, 'to' => $day] + $o),
            'top' => array_slice(Reports::produk(['from' => $t->subDays(6)->toDateString(), 'to' => $day] + $o), 0, 8), 'payments' => Reports::pembayaran(['from' => $day, 'to' => $day] + $o), 'targets' => Reports::target(['from' => $day, 'to' => $day] + $o),
            'insights' => Ctx::$user->can_do('produk.modal') ? Reports::insights($f) : [],
            'warnings' => DB::table('audit_logs')->where('business_id', Ctx::id())->where('warn', true)->where('happened_at', '>=', now()->subDays(2))->whereIn('outlet_id', $f['outlets'])->count(),
            'low_stock' => collect(Reports::stok($o))->where('low', true)->count(),
        ];

        return Ctx::$user->can_do('produk.modal') ? $d : self::strip($d);
    }

    public function forecast(Request $r)
    {
        Perm::need('stok.beli', 'laporan');

        return Reports::forecast(self::filter($r), 14);
    }

    public function audit(Request $r)
    {
        Perm::need('laporan');
        $f = self::filter($r);
        $names = \App\Models\User::withTrashed()->pluck('name', 'id');

        return DB::table('audit_logs')->where('business_id', Ctx::id())->where(fn ($q) => $q->whereIn('outlet_id', $f['outlets'])->orWhereNull('outlet_id'))
            ->whereBetween('happened_at', [$f['from'], $f['to'].' 23:59:59'])->when($r->boolean('warn'), fn ($q) => $q->where('warn', true))->orderByDesc('happened_at')->orderByDesc('id')->limit(500)->get()
            ->map(fn ($a) => ['id' => $a->id, 'action' => $a->action, 'summary' => $a->summary, 'user' => $names[$a->user_id] ?? null, 'approver' => $names[$a->approver_id] ?? null, 'warn' => (bool) $a->warn, 'at' => \Carbon\CarbonImmutable::parse($a->happened_at)->toIso8601ZuluString(), 'subject_type' => $a->subject_type, 'subject_id' => $a->subject_id]);
    }

    public function orders(Request $r)
    {
        Perm::need('laporan', 'kasir.jual');
        $f = self::filter($r);

        return \App\Models\Order::with('items', 'payments', 'refunds')->whereIn('outlet_id', $f['outlets'])
            ->when($r->filled('q'), fn ($q) => $q->where('no', 'like', '%'.addcslashes($r->query('q'), '%_\\').'%'), fn ($q) => $q->whereBetween('business_date', [$f['from'], $f['to']]))
            ->when($r->filled('customer_id'), fn ($q) => $q->where('customer_id', $r->query('customer_id')))->orderByDesc('sold_at')->limit(300)->get()->makeHidden('cogs');
    }
}
