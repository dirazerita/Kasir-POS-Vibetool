<?php

namespace App\Services;

use App\Models\CashMove;
use App\Models\Expense;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\Shift;
use App\Models\User;
use App\Support\Audit;
use App\Support\Ctx;
use App\Support\Fail;
use App\Support\Perm;
use App\Support\Settings;
use Carbon\CarbonImmutable;

class ShiftService
{
    public static function open(array $d, User $actor): Shift
    {
        $outlet = Perm::outlet($d['outlet_id'] ?? null, $actor);
        self::need($actor, 'kasir.shift');
        if ($s = Shift::find($d['id'] ?? '')) {
            return $s;
        }
        $open = Shift::where('outlet_id', $outlet->id)->where('device_id', Ctx::$device?->id)->whereNull('closed_at')->first();
        if ($open) {
            throw new Fail('Masih ada shift terbuka di perangkat ini.');
        }

        return Shift::create(['id' => $d['id'], 'outlet_id' => $outlet->id, 'device_id' => Ctx::$device?->id, 'user_id' => $actor->id,
            'opened_at' => self::at($d['opened_at'] ?? null), 'opening_cash' => max(0, (int) ($d['opening_cash'] ?? 0))]);
    }

    public static function move(array $d, User $actor): CashMove
    {
        self::need($actor, 'kasir.kas');
        if ($m = CashMove::find($d['id'] ?? '')) {
            return $m;
        }
        $s = Shift::find($d['shift_id'] ?? '') ?? throw new Fail('Shift tidak ditemukan.');
        Perm::outlet($s->outlet_id, $actor);
        if ($s->closed_at) {
            throw new Fail('Shift sudah ditutup.');
        }
        $amt = (int) ($d['amount'] ?? 0);
        $out = ($d['type'] ?? '') === 'keluar';
        $reason = trim((string) ($d['reason'] ?? ''));
        if ($amt < 0 || $reason === '') {
            throw new Fail('Isi jumlah dan alasannya.');
        }
        if ($amt === 0) { // buka laci tanpa transaksi
            Audit::log('buka_laci', "{$actor->name} membuka laci: $reason", ['outlet_id' => $s->outlet_id, 'user_id' => $actor->id, 'warn' => true]);
        }
        $date = Settings::today($s->outlet_id ? \App\Models\Outlet::find($s->outlet_id) : null);
        $m = CashMove::create(['id' => $d['id'], 'shift_id' => $s->id, 'type' => $out ? 'keluar' : 'masuk', 'amount' => $amt, 'reason' => mb_substr($reason, 0, 200), 'user_id' => $actor->id]);
        if ($out && ! empty($d['account_id'])) {
            $acc = \App\Models\Account::where('type', 'beban')->find($d['account_id']) ?? throw new Fail('Jenis pengeluaran tidak ditemukan.');
            $e = Expense::create(['outlet_id' => $s->outlet_id, 'account_id' => $acc->id, 'date' => $date, 'amount' => $amt, 'method' => 'tunai', 'note' => $reason, 'user_id' => $actor->id]);
            $m->update(['expense_id' => $e->id]);
            Books::post("beban|{$e->id}", $date, $reason, [$acc->code => $amt, '1101' => -$amt], $s->outlet_id, 'expense', $e->id);
        } else {
            Books::post("kas|{$m->id}", $date, $reason, ['1101' => $out ? -$amt : $amt, '1107' => $out ? $amt : -$amt], $s->outlet_id, 'kas', $m->id);
        }

        return $m;
    }

    /** Ringkasan shift; dipakai saat tutup dan di laporan. */
    public static function summary(Shift $s): array
    {
        $pay = Payment::where('shift_id', $s->id)->where('reversed', false)->selectRaw('method, sum(amount) as amount, count(*) as n, sum(fee) as fee')->groupBy('method')->get();
        $refunds = Refund::where('shift_id', $s->id)->get();
        $rf = [];
        foreach ($refunds as $r) {
            foreach ($r->payouts as $p) {
                $rf[$p['method']] = ($rf[$p['method']] ?? 0) + $p['amount'];
            }
        }
        $moves = CashMove::where('shift_id', $s->id)->get();
        $in = (int) $moves->where('type', 'masuk')->sum('amount');
        $out = (int) $moves->where('type', 'keluar')->sum('amount');
        $orders = \App\Models\Order::where('shift_id', $s->id)->where('status', 'selesai');
        $cash = (int) ($pay->firstWhere('method', 'tunai')->amount ?? 0);

        return [
            'payments' => $pay->map(fn ($p) => ['method' => $p->method, 'amount' => (int) $p->amount, 'n' => (int) $p->n])->values()->all(),
            'refunds' => $rf, 'cash_in' => $in, 'cash_out' => $out,
            'orders' => (clone $orders)->count(), 'sales' => (int) (clone $orders)->sum('total'), 'tax' => (int) (clone $orders)->sum('tax'), 'service' => (int) (clone $orders)->sum('service'),
            'discount' => (int) (clone $orders)->sum(\DB::raw('item_discount + order_discount')), 'tip' => (int) (clone $orders)->sum('tip'),
            'voids' => \App\Models\Order::where('shift_id', $s->id)->where('status', 'void')->count(),
            'expected_cash' => $s->opening_cash + $cash - ($rf['tunai'] ?? 0) + $in - $out,
        ];
    }

    public static function close(array $d, User $actor): Shift
    {
        $s = Shift::lockForUpdate()->find($d['shift_id'] ?? '') ?? throw new Fail('Shift tidak ditemukan.');
        $outlet = Perm::outlet($s->outlet_id, $actor);
        self::need($actor, 'kasir.shift');
        if ($s->closed_at) {
            return $s;
        }
        if ($s->user_id !== $actor->id && ! $actor->can_do('kasir.void')) {
            throw new Fail('Shift ini dibuka orang lain. Minta manajer menutupnya.');
        }
        $sum = self::summary($s);
        $count = max(0, (int) ($d['counted_cash'] ?? 0));
        $diff = $count - $sum['expected_cash'];
        $s->fill(['closed_at' => self::at($d['closed_at'] ?? null), 'closed_by' => $actor->id, 'expected_cash' => $sum['expected_cash'], 'counted_cash' => $count,
            'difference' => $diff, 'denominations' => $d['denominations'] ?? null, 'summary' => $sum, 'note' => mb_substr((string) ($d['note'] ?? ''), 0, 250) ?: null])->save();
        Books::post("shift|{$s->id}", Settings::today($outlet), 'Selisih kas tutup shift', ['1101' => $diff, '5204' => -$diff], $s->outlet_id, 'shift', $s->id);
        if ($diff !== 0) {
            Audit::log('selisih_kas', "Selisih kas ".Audit::rp($diff)." saat {$actor->name} menutup shift", ['outlet_id' => $s->outlet_id, 'subject_type' => 'shift', 'subject_id' => $s->id, 'user_id' => $actor->id, 'warn' => abs($diff) >= 10000]);
        }
        Hooks::fire('shift.tutup', ['id' => $s->id, 'difference' => $diff, 'sales' => $sum['sales']]);

        return $s;
    }

    private static function need(User $u, string $perm): void
    {
        $u->can_do($perm) || throw new Fail('Anda tidak punya hak: '.Perm::ALL[$perm].'.', 403);
    }

    private static function at(?string $iso): CarbonImmutable
    {
        $t = $iso ? CarbonImmutable::parse($iso)->utc() : CarbonImmutable::now();

        return $t->isFuture() ? CarbonImmutable::now() : $t;
    }
}
