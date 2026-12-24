<?php

namespace App\Services;

use App\Models\PayProfile;
use App\Models\RateTable;
use App\Support\Fail;
use Carbon\CarbonImmutable;

/**
 * PPh 21 dan BPJS untuk satu slip gaji. Tarif berasal dari config/gaji.php ditambah baris yang dibuat pemilik,
 * dipilih menurut tanggal berlaku. Hitungan mengikuti PMK 168/2023: tarif efektif tiap bulan, lalu hitung ulang
 * setahun di masa pajak terakhir.
 */
class PayrollTax
{
    public const KINDS = ['ter' => 'Tarif efektif PPh 21', 'ptkp' => 'PTKP', 'pasal17' => 'Tarif setahun dan biaya jabatan', 'dtp' => 'PPh 21 ditanggung pemerintah', 'bpjs_kes' => 'BPJS Kesehatan', 'jht' => 'JHT', 'jp' => 'JP', 'jkk' => 'JKK', 'jkm' => 'JKM'];

    /** @return array<int,array> semua baris tarif, terbaru dulu; baris pemilik mendahului bawaan di tanggal yang sama */
    public static function tables(): array
    {
        $own = RateTable::all()->map(fn ($r) => ['id' => $r->id, 'kind' => $r->kind, 'effective_on' => $r->effective_on->toDateString(), 'data' => $r->data, 'source' => $r->source, 'own' => true])->all();
        $all = array_merge($own, array_map(fn ($r) => $r + ['id' => null, 'own' => false], config('gaji')));
        usort($all, fn ($a, $b) => [$b['effective_on'], $b['own']] <=> [$a['effective_on'], $a['own']]);

        return $all;
    }

    public static function rate(array $tables, string $kind, string $on, bool $must = true): ?array
    {
        foreach ($tables as $t) {
            if ($t['kind'] === $kind && $t['effective_on'] <= $on) {
                return $t;
            }
        }

        return $must ? throw new Fail('Tarif '.self::KINDS[$kind].' untuk '.$on.' belum ada.') : null;
    }

    /** Periksa bentuk baris tarif yang diisi pemilik. */
    public static function check(string $kind, array $d): array
    {
        $int = fn ($v, $max) => is_numeric($v) && (int) $v == $v && $v >= 0 && $v <= $max ? (int) $v : throw new Fail('Angka tarif tidak sah.');
        $steps = function ($rows) use ($int) {
            is_array($rows) && $rows || throw new Fail('Isi minimal satu lapis tarif.');
            $last = 0;
            $out = [];
            foreach (array_values($rows) as $i => $r) {
                $end = $i === count($rows) - 1;
                $b = $end ? null : $int($r[0] ?? null, 10 ** 13);
                $b === null || $b > $last || throw new Fail('Batas lapis harus naik.');
                $last = $b ?? $last;
                $out[] = [$b, $int($r[1] ?? null, 1000000)];
            }

            return $out;
        };
        $share = fn ($cap) => ['usaha' => $int($d['usaha'] ?? null, 1000000), 'pekerja' => $int($d['pekerja'] ?? 0, 1000000)] + ($cap ? ['batas' => ($d['batas'] ?? null) ? $int($d['batas'], 10 ** 10) : null] : []);

        return match ($kind) {
            'ter' => ['A' => $steps($d['A'] ?? null), 'B' => $steps($d['B'] ?? null), 'C' => $steps($d['C'] ?? null)],
            'ptkp' => array_map(fn ($v) => [$int($v[0] ?? null, 10 ** 10), in_array($v[1] ?? '', ['A', 'B', 'C'], true) ? $v[1] : throw new Fail('Kategori PTKP harus A, B, atau C.')], array_intersect_key($d, config('gaji')[1]['data'])) + config('gaji')[1]['data'],
            'pasal17' => ['lapis' => $steps($d['lapis'] ?? null), 'jabatan_ppm' => $int($d['jabatan_ppm'] ?? 50000, 1000000), 'jabatan_bulan' => $int($d['jabatan_bulan'] ?? 500000, 10 ** 9), 'tanpa_nik_ppm' => $int($d['tanpa_nik_ppm'] ?? 200000, 1000000)],
            'dtp' => ['batas' => $int($d['batas'] ?? null, 10 ** 10), 'sampai' => preg_match('/^\d{4}-\d{2}$/', $d['sampai'] ?? '') ? $d['sampai'] : throw new Fail('Isi bulan terakhir.')],
            'bpjs_kes', 'jht', 'jp' => $share(true),
            'jkk' => ['kelas' => array_map(fn ($v) => $int($v, 1000000), array_pad(array_slice(array_values((array) ($d['kelas'] ?? [])), 0, 5), 5, null))],
            'jkm' => ['usaha' => $int($d['usaha'] ?? null, 1000000)],
            default => throw new Fail('Jenis tarif tidak dikenal.'),
        };
    }

    private static function part(int $base, int $ppm): int
    {
        return Cart::mulDiv($base, $ppm, 1000000);
    }

    /** Pajak setahun menurut lapis Pasal 17. */
    public static function yearly(int $pkp, array $lapis): int
    {
        $tax = $from = 0;
        foreach ($lapis as [$to, $ppm]) {
            $slice = ($to === null ? $pkp : min($pkp, $to)) - $from;
            if ($slice <= 0) {
                break;
            }
            $tax += intdiv($slice * $ppm, 1000000);
            $from = $to ?? $pkp;
        }

        return $tax;
    }

    /**
     * @param  array  $pay  {fixed: upah tetap sebulan, gross: seluruh penghasilan bulan ini sebelum iuran}
     * @param  array  $prior  slip bulan sebelumnya di tahun yang sama: [{tax_gross, tax_deduct, tax}]
     * @param  array  $s  {jkk_class: 1-5, floor: upah minimum untuk BPJS Kesehatan atau 0}
     */
    public static function compute(array $tables, PayProfile $p, string $period, array $pay, array $prior, array $s): array
    {
        $on = "$period-01";
        $fixed = max(0, $pay['fixed']);
        $lines = [];
        $emp = $com = $taxable = $deduct = 0;
        $add = function (string $key, int $company, int $worker, bool $inGross, bool $deductible) use (&$lines, &$emp, &$com, &$taxable, &$deduct) {
            $lines[$key] = ['usaha' => $company, 'pekerja' => $worker];
            $com += $company;
            $emp += $worker;
            $taxable += $inGross ? $company : 0;
            $deduct += $deductible ? $worker : 0;
        };
        $cap = fn (int $w, ?int $max) => $max ? min($w, $max) : $w;
        if ($fixed > 0 && $p->bpjs_kes) {
            $t = self::rate($tables, 'bpjs_kes', $on)['data'];
            $w = $cap(max($fixed, (int) $s['floor']), $t['batas']);
            $add('kesehatan', self::part($w, $t['usaha']), self::part($w, $t['pekerja']) + $p->extra_family * self::part($w, 10000), true, false);
        }
        if ($fixed > 0 && $p->bpjs_tk) {
            $add('jkk', self::part($fixed, self::rate($tables, 'jkk', $on)['data']['kelas'][max(1, min(5, (int) $s['jkk_class'])) - 1]), 0, true, false);
            $add('jkm', self::part($fixed, self::rate($tables, 'jkm', $on)['data']['usaha']), 0, true, false);
            $t = self::rate($tables, 'jht', $on)['data'];
            $w = $cap($fixed, $t['batas']);
            $add('jht', self::part($w, $t['usaha']), self::part($w, $t['pekerja']), false, true);
        }
        if ($fixed > 0 && $p->bpjs_jp) {
            $t = self::rate($tables, 'jp', $on)['data'];
            $w = $cap($fixed, $t['batas']);
            $add('jp', self::part($w, $t['usaha']), self::part($w, $t['pekerja']), false, true);
        }
        $out = ['bpjs' => $lines, 'bpjs_usaha' => $com, 'bpjs_pekerja' => $emp, 'tax_gross' => $pay['gross'] + $taxable, 'tax_deduct' => $deduct, 'tax' => 0, 'tax_note' => null, 'dtp' => 0, 'final' => false];
        if (! $s['tax']) {
            return $out;
        }
        $gross = $out['tax_gross'];
        $p17 = self::rate($tables, 'pasal17', $on)['data'];
        $ptkp = self::rate($tables, 'ptkp', $on)['data'][$p->ptkp] ?? throw new Fail('Status PTKP tidak dikenal.');
        $extra = $p->nik_valid ? 1000000 : 1000000 + $p17['tanpa_nik_ppm'];
        $end = $p->end_on?->format('Y-m');
        $final = $p->worker === 'tetap' && (substr($period, 5) === '12' || $end === $period);
        if ($final) {
            $months = count($prior) + 1;
            $all = array_sum(array_column($prior, 'tax_gross')) + $gross;
            $cut = min(self::part($all, $p17['jabatan_ppm']), $months * $p17['jabatan_bulan']);
            $joined = $p->start_on?->format('Y') === substr($period, 0, 4);
            $net = $all - $cut - array_sum(array_column($prior, 'tax_deduct')) - $deduct + ($joined ? $p->prev_net : 0);
            $pkp = intdiv(max(0, $net - $ptkp[0]), 1000) * 1000;
            $year = intdiv(self::yearly($pkp, $p17['lapis']) * $extra, 1000000);
            $paid = array_sum(array_column($prior, 'tax')) + ($joined ? $p->prev_tax : 0);
            $out['tax'] = $year - $paid;
            $out['final'] = true;
            $out['annual'] = ['gross' => $all, 'jabatan' => $cut, 'net' => $net, 'ptkp' => $ptkp[0], 'pkp' => $pkp, 'tax' => $year, 'withheld' => $paid, 'months' => $months];
            $out['tax_note'] = 'Hitung ulang setahun';
        } else {
            $ppm = 0;
            foreach (self::rate($tables, 'ter', $on)['data'][$ptkp[1]] as [$to, $r]) {
                if ($to === null || $gross <= $to) {
                    $ppm = $r;
                    break;
                }
            }
            $out['tax'] = intdiv(intdiv($gross * $ppm, 1000000) * $extra, 1000000);
            $out['tax_note'] = 'TER '.$ptkp[1].' '.rtrim(rtrim(number_format($ppm / 10000, 2, ',', ''), '0'), ',').'%';
        }
        $dtp = $p->dtp ? self::rate($tables, 'dtp', $on, false) : null;
        if ($dtp && $period <= $dtp['data']['sampai'] && $fixed <= $dtp['data']['batas']) {
            // Pajaknya dibayar pemerintah: tidak memotong gaji.
            $out['dtp'] = max(0, $out['tax']);
            $out['tax_note'] .= ', ditanggung pemerintah';
        }
        if ($out['tax'] < 0) {
            // Kelebihan yang dulu ditanggung pemerintah tidak dikembalikan ke karyawan.
            $out['tax'] = min(0, $out['tax'] + array_sum(array_column($prior, 'dtp')));
        }

        return $out;
    }

    /** Apakah bulan itu termasuk masa kerja karyawan. */
    public static function works(PayProfile $p, string $period): bool
    {
        $m = CarbonImmutable::parse("$period-01");

        return (! $p->start_on || $p->start_on->lte($m->endOfMonth())) && (! $p->end_on || $p->end_on->gte($m));
    }
}
