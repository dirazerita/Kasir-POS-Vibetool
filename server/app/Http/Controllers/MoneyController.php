<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\Attendance;
use App\Models\BankLine;
use App\Models\Expense;
use App\Models\Payment;
use App\Models\Payroll;
use App\Models\User;
use App\Services\Books;
use App\Services\StaffService;
use App\Support\Audit;
use App\Support\Ctx;
use App\Support\Fail;
use App\Support\Perm;
use App\Support\Settings;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** Pengeluaran, jurnal, rekonsiliasi bank, absensi, dan gaji. */
class MoneyController
{
    public function expenses(Request $r)
    {
        Perm::need('keuangan');
        $f = ReportController::filter($r);
        $acc = Account::pluck('name', 'id');

        return Expense::whereIn('outlet_id', $f['outlets'])->whereBetween('date', [$f['from'], $f['to']])->orderByDesc('date')->limit(500)->get()->each(fn ($e) => $e->setAttribute('account', $acc[$e->account_id] ?? '-'));
    }

    public function addExpense(Request $r)
    {
        Perm::need('keuangan');
        $d = $r->validate(['outlet_id' => 'required|uuid', 'account_id' => 'required|uuid', 'date' => 'required|date_format:Y-m-d', 'amount' => 'required|integer|min:1|max:3000000000', 'method' => 'required|in:brankas,transfer,pemilik', 'note' => 'nullable|string|max:200']);
        Perm::outlet($d['outlet_id']);
        $a = Account::whereIn('type', ['beban', 'aset'])->find($d['account_id']) ?? throw new Fail('Jenis pengeluaran tidak ditemukan.');
        $e = Expense::create($d + ['user_id' => Ctx::$user->id]);
        Books::post("beban|{$e->id}", $d['date'], $d['note'] ?? $a->name, [$a->code => $d['amount'], Books::cashAccount($d['method']) => -$d['amount']], $d['outlet_id'], 'expense', $e->id);

        return $e;
    }

    public function deleteExpense(string $id)
    {
        Perm::need('keuangan');
        $e = Expense::findOrFail($id);
        \App\Models\CashMove::where('expense_id', $id)->exists() && throw new Fail('Pengeluaran ini berasal dari kas laci dan tidak bisa dihapus.');
        Books::reverse('expense', $id, Settings::today(), 'Hapus pengeluaran');
        Audit::log('pengeluaran', 'Menghapus pengeluaran '.Audit::rp($e->amount).' '.$e->note, ['warn' => true]);
        $e->delete();

        return ['ok' => true];
    }

    /** Jurnal manual, misalnya setoran modal atau beli aset. */
    public function journal(Request $r)
    {
        Perm::need('keuangan');
        $d = $r->validate(['date' => 'required|date_format:Y-m-d', 'memo' => 'required|string|max:200', 'lines' => 'required|array|min:2|max:30', 'lines.*.account_id' => 'required|uuid', 'lines.*.debit' => 'nullable|integer|min:0|max:100000000000', 'lines.*.credit' => 'nullable|integer|min:0|max:100000000000']);
        $sum = [];
        foreach ($d['lines'] as $l) {
            $code = Account::whereKey($l['account_id'])->value('code') ?? throw new Fail('Akun tidak ditemukan.');
            $sum[$code] = ($sum[$code] ?? 0) + (int) ($l['debit'] ?? 0) - (int) ($l['credit'] ?? 0);
        }
        array_sum($sum) === 0 || throw new Fail('Jumlah debit dan kredit harus sama.');
        array_filter($sum) || throw new Fail('Jurnal kosong.');
        $id = (string) Str::uuid7();
        $j = Books::post("manual|$id", $d['date'], $d['memo'], $sum, null, 'manual', $id);
        Audit::log('jurnal', "Jurnal manual: {$d['memo']}");

        return $j;
    }

    // ------------------------------------------------------------------ bank

    public function bank(Request $r)
    {
        Perm::need('keuangan');
        $f = ReportController::filter($r);

        return ['lines' => BankLine::whereBetween('date', [$f['from'], $f['to']])->orderBy('date')->get(),
            'payments' => Payment::whereIn('outlet_id', $f['outlets'])->whereNotIn('method', ['tunai', 'tempo', 'tukar', 'saldo', 'kartu_hadiah', 'kanal'])->where('reversed', false)->whereBetween('business_date', [$f['from'], $f['to']])->whereNull('bank_line_id')->orderBy('paid_at')->limit(1000)->get()];
    }

    /** Impor mutasi bank, lalu cocokkan otomatis: nilai sama persis dan tanggal berjarak paling jauh 3 hari. */
    public function importBank(Request $r)
    {
        Perm::need('keuangan');
        $d = $r->validate(['rows' => 'required|array|min:1|max:3000', 'rows.*.date' => 'required|date_format:Y-m-d', 'rows.*.amount' => 'required|integer', 'rows.*.description' => 'nullable|string|max:250']);
        $n = $m = 0;
        $seen = [];
        foreach ($d['rows'] as $x) {
            $key = $x['date'].'|'.$x['amount'].'|'.($x['description'] ?? '');
            $seen[$key] = ($seen[$key] ?? 0) + 1; // dua mutasi kembar di satu berkas tetap dihitung dua
            $u = Ctx::id().'|'.sha1($key.'|'.$seen[$key]);
            if (BankLine::where('uniq', $u)->exists()) {
                continue;
            }
            $l = BankLine::create(['date' => $x['date'], 'amount' => $x['amount'], 'description' => $x['description'] ?? null, 'uniq' => $u]);
            $n++;
            if ($x['amount'] <= 0) {
                continue;
            }
            $day = \Carbon\CarbonImmutable::parse($x['date']);
            $base = Payment::whereIn('method', ['transfer', 'qris', 'qris_dinamis', 'kartu', 'edc', 'ewallet', 'link'])->where('reversed', false)->whereNull('bank_line_id');
            $p = (clone $base)->whereRaw('amount - fee = ?', [$x['amount']])->whereBetween('business_date', [$day->subDays(3)->toDateString(), $day->toDateString()])->orderByDesc('business_date')->first();
            if ($p) {
                $p->update(['bank_line_id' => $l->id]);
                $l->update(['status' => 'cocok']);
                $m++;

                continue;
            }
            // Pencairan harian: satu mutasi untuk semua transaksi satu cara bayar di satu hari.
            foreach (['qris', 'qris_dinamis', 'kartu', 'edc', 'link'] as $me) {
                for ($i = 0; $i <= 3; $i++) {
                    $q = (clone $base)->where('method', $me)->where('business_date', $day->subDays($i)->toDateString());
                    if ((clone $q)->count() > 1 && (int) (clone $q)->selectRaw('sum(amount - fee) s')->value('s') === (int) $x['amount']) {
                        $q->update(['bank_line_id' => $l->id]);
                        $l->update(['status' => 'cocok']);
                        $m++;

                        continue 3;
                    }
                }
            }
        }

        return ['imported' => $n, 'matched' => $m];
    }

    public function matchBank(Request $r, string $id)
    {
        Perm::need('keuangan');
        $l = BankLine::findOrFail($id);
        $ids = (array) $r->input('payment_ids', []);
        Payment::where('bank_line_id', $id)->update(['bank_line_id' => null]);
        if ($ids) {
            $sum = (int) Payment::whereIn('id', $ids)->selectRaw('sum(amount - fee) s')->value('s');
            if ($sum !== $l->amount && ! $r->boolean('force')) {
                throw new Fail('Selisih '.Audit::rp($l->amount - $sum).' antara mutasi dan pembayaran yang dipilih.', 422, ['diff' => $l->amount - $sum]);
            }
            Payment::whereIn('id', $ids)->update(['bank_line_id' => $id]);
        }
        $l->update(['status' => $ids ? 'cocok' : ($r->boolean('ignore') ? 'abaikan' : 'belum')]);

        return $l;
    }

    // ------------------------------------------------------------------ karyawan

    public function attendance(Request $r)
    {
        Perm::need('karyawan.ubah');
        $f = ReportController::filter($r);
        $names = User::withTrashed()->pluck('name', 'id');
        $tz = Settings::for()['timezone'];

        return Attendance::whereIn('outlet_id', $f['outlets'])->whereBetween('in_at', [\Carbon\CarbonImmutable::parse($f['from'], $tz)->utc(), \Carbon\CarbonImmutable::parse($f['to'], $tz)->endOfDay()->utc()])->orderByDesc('in_at')->limit(1000)->get()->each(fn ($a) => $a->setAttribute('name', $names[$a->user_id] ?? '-'));
    }

    public function fixAttendance(Request $r, string $id)
    {
        Perm::need('karyawan.ubah');
        $d = $r->validate(['in_at' => 'required|date', 'out_at' => 'nullable|date|after:in_at', 'note' => 'required|string|max:200']);
        $a = Attendance::findOrFail($id);
        $a->update(['in_at' => \Carbon\CarbonImmutable::parse($d['in_at'])->utc(), 'out_at' => isset($d['out_at']) ? \Carbon\CarbonImmutable::parse($d['out_at'])->utc() : null, 'note' => $d['note']]);
        Audit::log('absen', "Absensi diperbaiki: {$d['note']}", ['subject_type' => 'attendance', 'subject_id' => $id, 'warn' => true]);

        return $a;
    }

    public function photo(string $id, string $which)
    {
        Perm::need('karyawan.ubah');
        $a = Attendance::findOrFail($id);
        $p = ($which === 'pulang' ? $a->out_meta : $a->in_meta)['foto'] ?? null;
        $p && \Storage::disk('local')->exists($p) || throw new Fail('Foto tidak ada.', 404);

        return response(\Storage::disk('local')->get($p), 200, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, max-age=3600']);
    }

    public function payroll(Request $r)
    {
        Perm::need('karyawan.gaji');
        $names = User::withTrashed()->pluck('name', 'id');

        return array_map(fn ($p) => $p->toArray() + ['name' => $names[$p->user_id] ?? '-'], StaffService::payroll((string) $r->input('period')));
    }

    public function editPayroll(Request $r, string $id)
    {
        Perm::need('karyawan.gaji');
        $d = $r->validate(['bonus' => 'nullable|integer|min:0', 'deduction' => 'nullable|integer|min:0', 'note' => 'nullable|string|max:200']);
        $p = Payroll::findOrFail($id);
        $p->status === 'draf' || throw new Fail('Gaji ini sudah dibayar.');
        $keep = array_intersect_key($p->detail, array_flip(['days', 'minutes', 'late_minutes', 'base', 'commission']));
        $det = StaffService::slip(User::withTrashed()->findOrFail($p->user_id), $p->period, $keep + ['bonus' => (int) ($d['bonus'] ?? 0), 'deduction' => (int) ($d['deduction'] ?? 0), 'note' => $d['note'] ?? null]);
        $p->update(['detail' => $det, 'total' => StaffService::net($det)]);

        return $p;
    }

    /** Data pajak dan BPJS karyawan. */
    public function payProfiles(Request $r)
    {
        Perm::need('karyawan.gaji');

        return \App\Models\PayProfile::all();
    }

    public function savePayProfile(Request $r, string $id)
    {
        Perm::need('karyawan.gaji');
        $u = User::findOrFail($id);
        $d = $r->validate(['ptkp' => 'required|in:TK/0,TK/1,TK/2,TK/3,K/0,K/1,K/2,K/3', 'worker' => 'required|in:tetap,tidak_tetap', 'nik_valid' => 'boolean', 'dtp' => 'boolean', 'bpjs_kes' => 'boolean', 'bpjs_tk' => 'boolean', 'bpjs_jp' => 'boolean',
            'extra_family' => 'nullable|integer|between:0,10', 'start_on' => 'nullable|date_format:Y-m-d', 'end_on' => 'nullable|date_format:Y-m-d|after_or_equal:start_on', 'prev_net' => 'nullable|integer|min:0', 'prev_tax' => 'nullable|integer|min:0']);
        foreach (['extra_family', 'prev_net', 'prev_tax'] as $k) {
            $d[$k] = (int) ($d[$k] ?? 0);
        }
        $p = \App\Models\PayProfile::updateOrCreate(['user_id' => $u->id], $d);
        Audit::log('gaji', "Data pajak dan BPJS {$u->name} diubah", ['subject_type' => 'user', 'subject_id' => $id]);

        return $p;
    }

    public function rates()
    {
        Perm::need('karyawan.gaji');

        return \App\Services\PayrollTax::tables();
    }

    public function saveRate(Request $r)
    {
        Perm::need('karyawan.gaji');
        $d = $r->validate(['kind' => 'required|string', 'effective_on' => 'required|date_format:Y-m-d', 'source' => 'required|string|max:400', 'data' => 'required|array']);
        isset(\App\Services\PayrollTax::KINDS[$d['kind']]) || throw new Fail('Jenis tarif tidak dikenal.');
        $x = \App\Models\RateTable::updateOrCreate(['kind' => $d['kind'], 'effective_on' => $d['effective_on']], ['data' => \App\Services\PayrollTax::check($d['kind'], $d['data']), 'source' => $d['source']]);
        Audit::log('gaji', 'Tarif '.\App\Services\PayrollTax::KINDS[$d['kind']]." mulai {$d['effective_on']} disimpan. Sumber: {$d['source']}", ['warn' => true]);

        return $x;
    }

    public function deleteRate(string $id)
    {
        Perm::need('karyawan.gaji');
        $x = \App\Models\RateTable::findOrFail($id);
        $x->delete();
        Audit::log('gaji', 'Tarif '.\App\Services\PayrollTax::KINDS[$x->kind]." mulai {$x->effective_on->toDateString()} dihapus", ['warn' => true]);

        return ['ok' => true];
    }

    public function payPayroll(Request $r, string $id)
    {
        Perm::need('karyawan.gaji');

        return StaffService::pay(Payroll::findOrFail($id), (string) $r->input('method', 'transfer'), $r->input('date') ?: Settings::today());
    }

    /** Bayar hasil titipan ke pemasok konsinyasi. */
    public function payConsignor(Request $r)
    {
        Perm::need('keuangan');
        $d = $r->validate(['supplier_id' => 'required|uuid', 'amount' => 'required|integer|min:1', 'method' => 'required|in:brankas,transfer,pemilik']);
        $n = \App\Models\Supplier::whereKey($d['supplier_id'])->value('name') ?? throw new Fail('Pemasok tidak ditemukan.');
        $id = (string) Str::uuid7();
        Books::post("titip|$id", Settings::today(), "Bayar titipan $n", ['2109' => $d['amount'], Books::cashAccount($d['method']) => -$d['amount']], null, 'titipan', $d['supplier_id']);

        return ['ok' => true];
    }
}
