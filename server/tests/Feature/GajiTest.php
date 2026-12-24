<?php

namespace Tests\Feature;

use App\Models\PayProfile;
use App\Models\Payroll;
use App\Services\PayrollTax;
use App\Support\Ctx;
use Tests\TestCase;

/** PPh 21 dan BPJS. Angka acuan dari contoh di PP 58/2023 dan lampiran PMK 168/2023. */
class GajiTest extends TestCase
{
    /** Iuran pensiun contoh resmi berupa rupiah tetap; ditiru dengan 1% dari upah berbatas. */
    private function rates(int $pension): array
    {
        return array_merge([['kind' => 'jp', 'effective_on' => '2024-01-01', 'source' => 'uji', 'data' => ['usaha' => 0, 'pekerja' => 10000, 'batas' => $pension * 100]]],
            array_values(array_filter(config('gaji'), fn ($r) => $r['kind'] !== 'jp')));
    }

    /** @return int[] pajak tiap bulan */
    private function year(array $profile, int $from, int $to, callable $gross, int $pension, int $year = 2024): array
    {
        $p = new PayProfile($profile + ['worker' => 'tetap', 'nik_valid' => true, 'bpjs_jp' => $pension > 0]);
        $prior = $tax = [];
        for ($m = $from; $m <= $to; $m++) {
            $g = $gross($m);
            $x = PayrollTax::compute($this->rates($pension), $p, sprintf('%d-%02d', $year, $m), ['fixed' => max($g, $pension * 100), 'gross' => $g], $prior, ['tax' => true, 'jkk_class' => 1, 'floor' => 0]);
            $prior[] = $x;
            $tax[$m] = $x['tax'];
        }

        return $tax;
    }

    private function ter(string $ptkp, int $gross): int
    {
        return PayrollTax::compute(config('gaji'), new PayProfile(['ptkp' => $ptkp, 'worker' => 'tetap', 'nik_valid' => true]), '2026-05', ['fixed' => $gross, 'gross' => $gross], [], ['tax' => true, 'jkk_class' => 1, 'floor' => 0])['tax'];
    }

    public function test_tarif_efektif_sesuai_contoh_resmi(): void
    {
        $this->assertSame(34000, $this->ter('K/2', 6_800_000));
        $this->assertSame(3_300_000, $this->ter('K/3', 30_000_000));
        $this->assertSame(12_000_000, $this->ter('TK/0', 60_000_000));
        $this->assertSame([3_910_400, 4_911_200, 9_014_400], [$this->ter('K/0', 30_080_000), $this->ter('K/0', 35_080_000), $this->ter('K/0', 50_080_000)]);
        // Batas lapis termasuk di lapis bawah.
        $this->assertSame([0, 13500], [$this->ter('TK/0', 5_400_000), $this->ter('TK/0', 5_400_001)]);
        foreach (config('gaji')[0]['data'] as $k => $rows) {
            $this->assertCount(['A' => 44, 'B' => 40, 'C' => 41][$k], $rows);
            $this->assertNull(end($rows)[0]);
        }
    }

    public function test_hitung_ulang_di_masa_pajak_terakhir(): void
    {
        $x = $this->year(['ptkp' => 'K/0'], 1, 12, fn () => 15_000_000, 150_000);
        $this->assertSame(array_fill(1, 11, 900_000) + [12 => 1_155_000], $x);
        // Mulai bekerja September: tidak disetahunkan, PTKP penuh, kelebihan potong dikembalikan.
        $x = $this->year(['ptkp' => 'TK/0', 'start_on' => '2024-09-01'], 9, 12, fn () => 15_500_000, 100_000);
        $this->assertSame([1_085_000, 1_085_000, 1_085_000, -2_975_000], array_values($x));
        // Berhenti Agustus.
        $x = $this->year(['ptkp' => 'TK/0', 'end_on' => '2024-08-31'], 1, 8, fn () => 17_500_000, 100_000);
        $this->assertSame([...array_fill(0, 7, 1_400_000), -3_620_000], array_values($x));
    }

    public function test_tidak_tetap_tanpa_nik_dan_ditanggung_pemerintah(): void
    {
        $go = fn (array $p, string $period, int $g, array $prior = []) => PayrollTax::compute(config('gaji'), new PayProfile($p + ['ptkp' => 'TK/0', 'worker' => 'tetap', 'nik_valid' => true]), $period, ['fixed' => $g, 'gross' => $g], $prior, ['tax' => true, 'jkk_class' => 1, 'floor' => 0]);
        $this->assertSame([false, 200_000], [($x = $go(['worker' => 'tidak_tetap'], '2026-12', 10_000_000))['final'], $x['tax']]);
        $this->assertSame(240_000, $go(['nik_valid' => false], '2026-05', 10_000_000)['tax']);
        $x = $go(['dtp' => true], '2026-05', 10_000_000);
        $this->assertSame([200_000, 200_000], [$x['tax'], $x['dtp']]);
        $this->assertSame(0, $go(['dtp' => true], '2026-05', 10_000_001)['dtp']);
        $this->assertSame(0, $go(['dtp' => true], '2027-05', 9_000_000)['dtp']);
        // Kelebihan yang ditanggung pemerintah tidak menjadi uang karyawan.
        $this->assertSame(0, $go(['dtp' => true], '2026-12', 1_000_000, array_fill(0, 3, $go(['dtp' => true], '2026-05', 10_000_000)))['tax']);
    }

    public function test_iuran_bpjs_mengikuti_tanggal_dan_batas_upah(): void
    {
        $p = new PayProfile(['ptkp' => 'TK/0', 'worker' => 'tetap', 'nik_valid' => true, 'bpjs_kes' => true, 'bpjs_tk' => true, 'bpjs_jp' => true]);
        $go = fn (string $m, int $f, int $floor = 0) => PayrollTax::compute(config('gaji'), $p, $m, ['fixed' => $f, 'gross' => $f], [], ['tax' => false, 'jkk_class' => 2, 'floor' => $floor]);
        $x = $go('2026-05', 5_000_000)['bpjs'];
        $this->assertSame(['usaha' => 200_000, 'pekerja' => 50_000], $x['kesehatan']);
        $this->assertSame([27_000, 15_000], [$x['jkk']['usaha'], $x['jkm']['usaha']]);
        $this->assertSame(['usaha' => 185_000, 'pekerja' => 100_000], $x['jht']);
        $this->assertSame(['usaha' => 100_000, 'pekerja' => 50_000], $x['jp']);
        $this->assertSame(480_000, $go('2026-12', 20_000_000)['bpjs']['kesehatan']['usaha']);
        $this->assertSame([105_474, 110_863], [$go('2026-02', 20_000_000)['bpjs']['jp']['pekerja'], $go('2026-03', 20_000_000)['bpjs']['jp']['pekerja']]);
        $this->assertSame(200_000, $go('2026-05', 3_000_000, 5_000_000)['bpjs']['kesehatan']['usaha']);
        // Iuran yang ditanggung perusahaan untuk kesehatan, JKK, dan JKM ikut menjadi penghasilan kena pajak; JHT dan JP tidak.
        $this->assertSame(5_000_000 + 200_000 + 27_000 + 15_000, $go('2026-05', 5_000_000)['tax_gross']);
    }

    public function test_slip_pembukuan_dan_tarif_buatan_pemilik(): void
    {
        $this->boot(['payroll_tax' => true, 'payroll_jkk_class' => 2]);
        $usaha = Ctx::business();
        $this->cashier->update(['pay_type' => 'bulanan', 'base_pay' => 9_000_000, 'allowance' => 1_000_000]);
        $prof = ['ptkp' => 'TK/0', 'worker' => 'tetap', 'nik_valid' => true, 'bpjs_kes' => true, 'bpjs_tk' => true, 'bpjs_jp' => true];
        $this->as($this->owner)->putJson("/api/pay-profiles/{$this->cashier->id}", $prof)->assertSuccessful();
        $slip = fn () => collect($this->as($this->owner)->postJson('/api/payroll', ['period' => '2026-05'])->assertOk()->json())->firstWhere('user_id', $this->cashier->id);
        $s = $slip();
        // Bruto pajak 10.000.000 + 4% + 0,54% + 0,3% = 10.484.000, TER A 2,5%
        $this->assertSame([10_484_000, 262_100, 400_000, 400_000 + 54_000 + 30_000 + 370_000 + 200_000], [$s['detail']['tax_gross'], $s['detail']['tax'], $s['detail']['bpjs_pekerja'], $s['detail']['bpjs_usaha']]);
        $this->assertSame(10_000_000 - 262_100 - 400_000, $s['total']);
        // Potongan dan bonus yang diubah menghitung ulang pajaknya.
        $e = $this->as($this->owner)->putJson("/api/payroll/{$s['id']}", ['bonus' => 1_000_000, 'deduction' => 50_000])->assertOk()->json();
        $this->assertSame([11_484_000, 401_940], [$e['detail']['tax_gross'], $e['detail']['tax']]);
        $this->as($this->owner)->postJson("/api/payroll/{$s['id']}/pay", ['method' => 'transfer'])->assertOk();
        Ctx::set($usaha);
        $this->assertSame(-401_940, $this->balance('2102'));
        $this->assertSame(-($e['detail']['bpjs_usaha'] + 400_000), $this->balance('2107'));
        $this->assertSame($e['detail']['bpjs_usaha'], $this->balance('5211'));
        $this->assertSame(11_000_000 - 50_000, $this->balance('5201'));
        $this->assertBooks();
        // Tarif baru hanya berlaku mulai tanggalnya, dan slip yang sudah dibayar tidak berubah.
        $new = ['kind' => 'jkm', 'effective_on' => '2026-06-01', 'source' => 'Peraturan uji', 'data' => ['usaha' => 5000]];
        $id = $this->as($this->owner)->postJson('/api/pay-rates', $new)->assertStatus(201)->json('id');
        $this->assertSame($e['total'], $slip()['total']);
        $this->as($this->owner)->postJson('/api/payroll', ['period' => '2026-06'])->assertOk();
        Ctx::set($usaha);
        $this->assertSame(50_000, Payroll::where('period', '2026-06')->where('user_id', $this->cashier->id)->first()->detail['bpjs']['jkm']['usaha']);
        $this->as($this->owner)->postJson('/api/pay-rates', ['kind' => 'ter', 'data' => ['A' => [[5000, 1], [4000, 2], [null, 3]]]] + $new)->assertStatus(422);
        $this->as($this->owner)->deleteJson("/api/pay-rates/$id")->assertOk();
        $this->as($this->manager)->getJson('/api/pay-rates')->assertStatus($this->manager->can_do('karyawan.gaji') ? 200 : 403);
        $this->as($this->cashier)->getJson('/api/pay-profiles')->assertStatus(403);
    }
}
