<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Journal;
use App\Support\Ctx;
use App\Support\Fail;

/** Pembukuan berpasangan. Setiap kejadian uang atau stok membuat jurnal yang seimbang, sekali saja. */
class Books
{
    public const CHART = [
        ['1101', 'Kas laci', 'aset'], ['1102', 'Bank dan uang digital', 'aset'], ['1103', 'Piutang pelanggan', 'aset'],
        ['1104', 'Persediaan', 'aset'], ['1106', 'Piutang aplikasi pesan antar', 'aset'], ['1107', 'Kas brankas', 'aset'],
        ['1201', 'Aset tetap', 'aset'],
        ['2101', 'Utang usaha', 'utang'], ['2102', 'Utang pajak', 'utang'], ['2103', 'Uang muka pelanggan', 'utang'],
        ['2104', 'Saldo pelanggan dan kartu hadiah', 'utang'], ['2106', 'Utang tip karyawan', 'utang'],
        ['2107', 'Utang BPJS', 'utang'], ['2108', 'Modal barang tanpa stok', 'utang'], ['2109', 'Utang konsinyasi', 'utang'],
        ['3101', 'Modal pemilik', 'modal'], ['3102', 'Pengambilan pemilik', 'modal'],
        ['4101', 'Penjualan', 'pendapatan'], ['4102', 'Pendapatan service', 'pendapatan'], ['4103', 'Pendapatan ongkir', 'pendapatan'],
        ['4104', 'Potongan penjualan', 'pendapatan'], ['4105', 'Pembulatan', 'pendapatan'], ['4106', 'Retur penjualan', 'pendapatan'],
        ['4107', 'Pendapatan lain', 'pendapatan'],
        ['5101', 'Harga pokok penjualan', 'beban'], ['5201', 'Gaji', 'beban'], ['5202', 'Sewa', 'beban'], ['5203', 'Biaya QRIS, kartu, dan aplikasi', 'beban'],
        ['5204', 'Selisih kas', 'beban'], ['5205', 'Selisih dan kerusakan stok', 'beban'], ['5206', 'Listrik, air, internet', 'beban'],
        ['5207', 'Perlengkapan', 'beban'], ['5208', 'Transportasi', 'beban'], ['5209', 'Pemasaran', 'beban'], ['5210', 'Penyusutan', 'beban'], ['5211', 'Iuran BPJS perusahaan', 'beban'], ['5299', 'Beban lain', 'beban'],
    ];

    private static array $cache = [];

    public static function seedChart(): void
    {
        foreach (self::CHART as [$c, $n, $t]) {
            Account::firstOrCreate(['code' => $c], ['name' => $n, 'type' => $t, 'system' => true]);
        }
    }

    public static function id(string $code): string
    {
        $k = Ctx::id().$code;

        if (! isset(self::$cache[$k])) {
            $id = Account::where('code', $code)->value('id');
            // Akun bawaan yang baru ada di versi ini dibuat saat pertama dipakai.
            $id || self::seedChart();
            self::$cache[$k] = $id ?? Account::where('code', $code)->value('id') ?? throw new Fail("Akun $code tidak ada.");
        }

        return self::$cache[$k];
    }

    public static function flush(): void
    {
        self::$cache = [];
    }

    /** @param array<string,int> $lines kode akun => nilai (+ debit, - kredit) */
    public static function post(string $uniq, string $date, string $memo, array $lines, ?string $outletId = null, ?string $refType = null, ?string $refId = null): ?Journal
    {
        $lines = array_filter($lines);
        if (! $lines) {
            return null;
        }
        if (array_sum($lines) !== 0) {
            throw new \LogicException("Jurnal $uniq tidak seimbang: ".json_encode($lines));
        }
        $uniq = Ctx::id().'|'.$uniq;
        if ($old = Journal::where('uniq', $uniq)->first()) {
            return $old;
        }
        $j = Journal::create(['outlet_id' => $outletId, 'date' => $date, 'memo' => mb_substr($memo, 0, 250), 'uniq' => $uniq,
            'ref_type' => $refType, 'ref_id' => $refId, 'user_id' => Ctx::$user?->id]);
        foreach ($lines as $code => $v) {
            $j->lines()->create(['account_id' => strlen((string) $code) > 10 ? $code : self::id((string) $code), 'debit' => max(0, $v), 'credit' => max(0, -$v)]);
        }

        return $j;
    }

    /** Jurnal balik untuk pembatalan. */
    public static function reverse(string $refType, string $refId, string $date, string $memo): void
    {
        $sum = [];
        $outlet = null;
        foreach (Journal::with('lines')->where('ref_type', $refType)->where('ref_id', $refId)->get() as $j) {
            $outlet = $j->outlet_id;
            foreach ($j->lines as $l) {
                $sum[$l->account_id] = ($sum[$l->account_id] ?? 0) - $l->debit + $l->credit;
            }
        }
        self::post("balik|$refType|$refId", $date, $memo, $sum, $outlet, $refType.'_balik', $refId);
    }

    /** Akun tempat uang masuk untuk suatu cara bayar. */
    public static function cashAccount(string $method): string
    {
        return match ($method) {
            'tunai' => '1101',
            'brankas' => '1107',
            'tempo', 'piutang' => '1103',
            'kartu_hadiah', 'saldo', 'tukar' => '2104',
            'kanal' => '1106',
            'utang' => '2101',
            'pemilik' => '3101',
            default => '1102',
        };
    }
}
