<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Outlet;
use App\Models\Payroll;
use App\Models\PayProfile;
use App\Models\Product;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Support\Ctx;
use App\Support\Fail;
use App\Support\Settings;
use Carbon\CarbonImmutable;

class StaffService
{
    /** Absen masuk atau pulang. Jarak dari outlet dihitung bila lokasinya ada. */
    public static function clock(array $d, User $u): Attendance
    {
        $outlet = Outlet::find(Ctx::$device?->outlet_id ?? $d['outlet_id'] ?? '') ?? throw new Fail('Outlet tidak ditemukan.');
        $s = Settings::for($outlet);
        $at = CarbonImmutable::parse($d['at'] ?? 'now')->utc();
        if ($at->isFuture()) {
            $at = CarbonImmutable::now();
        }
        $meta = array_filter(['lat' => $d['lat'] ?? null, 'lng' => $d['lng'] ?? null], fn ($v) => $v !== null);
        if ($meta && $outlet->lat !== null && $outlet->lng !== null) {
            $meta['jarak_m'] = (int) self::distance($d['lat'], $d['lng'], $outlet->lat, $outlet->lng);
            $meta['luar_area'] = $meta['jarak_m'] > $s['attendance_radius_m'];
        }
        if (! empty($d['photo']) && is_string($d['photo']) && preg_match('#^data:image/jpeg;base64,([A-Za-z0-9+/=]+)$#', $d['photo'], $m) && strlen($m[1]) < 300_000) {
            $path = 'absen/'.Ctx::id().'/'.\Illuminate\Support\Str::uuid7().'.jpg';
            \Illuminate\Support\Facades\Storage::disk('local')->put($path, base64_decode($m[1]));
            $meta['foto'] = $path;
        }
        $a = Attendance::where('user_id', $u->id)->whereNull('out_at')->where('in_at', '>=', now()->subHours(20))->latest('in_at')->first();
        if (($d['type'] ?? '') === 'pulang') {
            $a || throw new Fail('Belum ada absen masuk hari ini.');
            $a->update(['out_at' => $at, 'out_meta' => $meta ?: null]);

            return $a;
        }
        if ($a) {
            return $a;
        }
        $l = $at->setTimezone($s['timezone']);
        $sch = WorkSchedule::where('user_id', $u->id)->whereDate('date', $l->toDateString())->orderBy('start')->first();
        $late = $sch ? max(0, (int) $l->startOfDay()->setTimeFromTimeString($sch->start)->diffInMinutes($l, false)) : 0;

        return Attendance::create(['outlet_id' => $outlet->id, 'user_id' => $u->id, 'in_at' => $at, 'in_meta' => $meta ?: null, 'late_minutes' => $late]);
    }

    public static function distance(float $a, float $b, float $c, float $d): float
    {
        $x = sin(deg2rad($c - $a) / 2) ** 2 + cos(deg2rad($a)) * cos(deg2rad($c)) * sin(deg2rad($d - $b) / 2) ** 2;

        return 6371000 * 2 * asin(min(1, sqrt($x)));
    }

    /** Komisi per orang: tarif produk, kalau tidak ada tarif karyawan. Barang yang diretur tidak dihitung. */
    public static function commissions(string $from, string $to, ?string $userId = null): array
    {
        $rows = OrderItem::query()->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.business_id', Ctx::id())->where('orders.status', 'selesai')->whereBetween('orders.business_date', [$from, $to])
            ->where('order_items.voided', false)
            ->get(['order_items.staff_id', 'orders.cashier_id', 'order_items.product_id', 'order_items.net', 'order_items.qty_m', 'order_items.refunded_m']);
        $prod = Product::withTrashed()->whereIn('id', $rows->pluck('product_id')->unique()->filter())->get(['id', 'commission_bp', 'commission_amount'])->keyBy('id');
        $users = User::withTrashed()->get()->keyBy('id');
        $out = [];
        foreach ($rows as $r) {
            $uid = $r->staff_id ?? $r->cashier_id;
            if (! $uid || ($userId && $uid !== $userId) || ! isset($users[$uid]) || $r->qty_m <= 0) {
                continue;
            }
            $q = $r->qty_m - $r->refunded_m;
            $net = Cart::mulDiv($r->net, $q, $r->qty_m);
            $p = $prod[$r->product_id] ?? null;
            $c = $p && $p->commission_amount > 0 ? Cart::mulDiv($p->commission_amount, $q, 1000)
                : Cart::mulDiv($net, $p && $p->commission_bp > 0 ? $p->commission_bp : $users[$uid]->commission_bp, 10000);
            $out[$uid] ??= ['user_id' => $uid, 'name' => $users[$uid]->name, 'sales' => 0, 'items' => 0, 'commission' => 0];
            $out[$uid]['sales'] += $net;
            $out[$uid]['items']++;
            $out[$uid]['commission'] += $c;
        }

        return array_values($out);
    }

    /** Hitung gaji satu periode (YYYY-MM). Draf boleh dihitung ulang, yang sudah dibayar tidak berubah. */
    public static function payroll(string $period): array
    {
        preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period) || throw new Fail('Periode tidak sah.');
        $from = "$period-01";
        $to = CarbonImmutable::parse($from)->endOfMonth()->toDateString();
        $com = collect(self::commissions($from, $to))->keyBy('user_id');
        $tz = Settings::for()['timezone'];
        $out = [];
        $rates = null;
        $prof = PayProfile::all()->keyBy('user_id');
        foreach (User::where('active', true)->get() as $u) {
            if (isset($prof[$u->id]) && ! PayrollTax::works($prof[$u->id], $period)) {
                Payroll::where('user_id', $u->id)->where('period', $period)->where('status', 'draf')->delete();

                continue;
            }
            $old = Payroll::where('user_id', $u->id)->where('period', $period)->first();
            if ($old?->status === 'dibayar') {
                $out[] = $old;

                continue;
            }
            $att = Attendance::where('user_id', $u->id)->whereNotNull('out_at')
                ->whereBetween('in_at', [CarbonImmutable::parse($from, $tz)->utc(), CarbonImmutable::parse($to, $tz)->endOfDay()->utc()])->get();
            $days = $att->map(fn ($a) => $a->in_at->setTimezone($tz)->toDateString())->unique()->count();
            $min = (int) $att->sum(fn ($a) => $a->in_at->diffInMinutes($a->out_at));
            $base = match ($u->pay_type) {
                'harian' => $u->base_pay * $days,
                'jam' => Cart::mulDiv($u->base_pay, $min, 60),
                default => $u->base_pay,
            };
            $prev = $old?->detail ?? [];
            $in = ['days' => $days, 'minutes' => $min, 'late_minutes' => (int) $att->sum('late_minutes'), 'base' => $base, 'commission' => $com[$u->id]['commission'] ?? 0,
                'bonus' => (int) ($prev['bonus'] ?? 0), 'deduction' => (int) ($prev['deduction'] ?? 0), 'note' => $prev['note'] ?? null];
            $det = self::slip($u, $period, $in, $rates ??= PayrollTax::tables());
            $out[] = Payroll::updateOrCreate(['user_id' => $u->id, 'period' => $period], ['detail' => $det, 'total' => self::net($det), 'status' => 'draf']);
        }

        return $out;
    }

    /** Satu slip lengkap dengan BPJS dan PPh 21. */
    public static function slip(User $u, string $period, array $in, ?array $rates = null): array
    {
        $s = Settings::for();
        $p = PayProfile::where('user_id', $u->id)->first() ?? new PayProfile(['ptkp' => 'TK/0', 'worker' => 'tetap', 'nik_valid' => true]);
        $det = ['pay_type' => $u->pay_type, 'rate' => $u->base_pay, 'allowance' => $u->allowance] + $in;
        $prior = Payroll::where('user_id', $u->id)->where('period', '>=', substr($period, 0, 4).'-01')->where('period', '<', $period)->orderBy('period')->get()
            ->map(fn ($x) => ['tax_gross' => $x->detail['tax_gross'] ?? self::gross($x->detail), 'tax_deduct' => $x->detail['tax_deduct'] ?? 0, 'tax' => $x->detail['tax'] ?? 0, 'dtp' => $x->detail['dtp'] ?? 0])->all();
        // Upah untuk iuran: gaji pokok dan tunjangan tetap; upah harian dihitung 25 hari (PP 44/2015).
        $fixed = $u->allowance + match ($u->pay_type) {
            'harian' => $u->base_pay * 25,
            'jam' => $in['base'],
            default => $u->base_pay,
        };

        return $det + PayrollTax::compute($rates ?? PayrollTax::tables(), $p, $period, ['fixed' => $in['base'] > 0 ? $fixed : 0, 'gross' => self::gross($det)], $prior,
            ['tax' => $s['payroll_tax'], 'jkk_class' => $s['payroll_jkk_class'], 'floor' => $s['payroll_umk']]);
    }

    private static function gross(array $d): int
    {
        return $d['base'] + $d['allowance'] + $d['commission'] + $d['bonus'];
    }

    public static function net(array $d): int
    {
        return max(0, self::gross($d) - $d['deduction'] - ($d['bpjs_pekerja'] ?? 0) - ($d['tax'] ?? 0) + ($d['dtp'] ?? 0));
    }

    public static function pay(Payroll $p, string $method, string $date): Payroll
    {
        $p = Payroll::lockForUpdate()->find($p->id);
        if ($p->status === 'dibayar') {
            return $p;
        }
        in_array($method, ['tunai', 'brankas', 'transfer', 'pemilik'], true) || throw new Fail('Cara bayar tidak dikenal.');
        $name = User::withTrashed()->whereKey($p->user_id)->value('name');
        $d = $p->detail;
        $tax = ($d['tax'] ?? 0) - ($d['dtp'] ?? 0);
        $com = $d['bpjs_usaha'] ?? 0;
        $emp = $d['bpjs_pekerja'] ?? 0;
        // Beban gaji adalah yang diterima ditambah yang dipotong; potongan dan iuran menjadi utang sampai disetor.
        Books::post("gaji|{$p->id}", $date, "Gaji $name {$p->period}", ['5201' => $p->total + $tax + $emp, '5211' => $com, '2102' => -$tax, '2107' => -($com + $emp), Books::cashAccount($method) => -$p->total], null, 'payroll', $p->id);
        $p->update(['status' => 'dibayar', 'paid_on' => $date]);

        return $p;
    }
}
