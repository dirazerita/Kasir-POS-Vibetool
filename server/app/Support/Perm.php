<?php

namespace App\Support;

class Perm
{
    public const ALL = [
        'kasir.jual' => 'Berjualan',
        'kasir.diskon' => 'Memberi diskon di atas batas',
        'kasir.harga' => 'Mengubah harga saat jual',
        'kasir.void' => 'Membatalkan transaksi (void)',
        'kasir.refund' => 'Retur dan refund',
        'kasir.shift' => 'Buka dan tutup shift',
        'kasir.kas' => 'Kas masuk/keluar dan buka laci',
        'meja' => 'Melayani meja dan pesanan terbuka',
        'dapur' => 'Layar dapur',
        'produk.lihat' => 'Melihat produk',
        'produk.ubah' => 'Mengubah produk dan harga',
        'produk.modal' => 'Melihat harga modal dan laba',
        'stok.lihat' => 'Melihat stok',
        'stok.ubah' => 'Opname, transfer, produksi, barang rusak',
        'stok.beli' => 'Pembelian dan pemasok',
        'pelanggan.lihat' => 'Melihat pelanggan',
        'pelanggan.ubah' => 'Mengubah pelanggan',
        'pelanggan.piutang' => 'Jual tempo dan terima cicilan',
        'promo.ubah' => 'Promo, voucher, kartu hadiah',
        'karyawan.ubah' => 'Karyawan, jadwal, absensi',
        'karyawan.gaji' => 'Gaji dan komisi',
        'keuangan' => 'Pengeluaran, jurnal, utang, rekonsiliasi',
        'laporan' => 'Laporan',
        'pengaturan' => 'Pengaturan usaha, perangkat, pembayaran',
    ];

    public static function defaults(): array
    {
        $all = array_keys(self::ALL);

        return [
            'Pemilik' => $all,
            'Manajer' => array_values(array_diff($all, ['karyawan.gaji', 'pengaturan'])),
            'Kasir' => ['kasir.jual', 'kasir.shift', 'meja', 'produk.lihat', 'stok.lihat', 'pelanggan.lihat', 'pelanggan.ubah'],
            'Pelayan' => ['meja', 'produk.lihat'],
            'Dapur' => ['dapur', 'produk.lihat'],
            'Gudang' => ['produk.lihat', 'produk.ubah', 'stok.lihat', 'stok.ubah', 'stok.beli'],
            'Akuntan' => ['produk.lihat', 'produk.modal', 'stok.lihat', 'pelanggan.lihat', 'keuangan', 'laporan', 'karyawan.gaji'],
        ];
    }

    public static function need(string ...$any): void
    {
        $u = Ctx::$user;
        if ($u) {
            foreach ($any as $p) {
                if ($u->can_do($p)) {
                    return;
                }
            }
        }
        throw new Fail('Anda tidak punya hak untuk ini. Minta pemilik atau manajer: '.(self::ALL[$any[0]] ?? $any[0]).'.', 403);
    }

    /** Pastikan pengguna boleh bekerja di outlet ini, dan outletnya memang milik usaha ini. */
    public static function outlet(?string $id, ?\App\Models\User $u = null): \App\Models\Outlet
    {
        $o = $id ? \App\Models\Outlet::find($id) : null;
        $u ??= Ctx::$user;
        if (! $o || ($u && ! $u->allows_outlet($o->id))) {
            throw new Fail('Outlet tidak ditemukan atau Anda tidak punya akses ke sana.', 403);
        }

        return $o;
    }
}
