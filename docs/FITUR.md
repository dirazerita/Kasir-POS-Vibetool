# Keadaan tiap fitur

Semua 137 fitur dari [matriks 37 pesaing](riset/MATRIKS.md), dengan keadaan sebenarnya di aplikasi ini. Dibuat oleh `tools/buat_fitur.py` dari `riset/keadaan.txt`; ubah berkas itu bila keadaannya berubah.

| Keadaan | Jumlah | Artinya |
|---|---:|---|
| Jalan | 114 | Bisa dipakai sekarang |
| Jalan, belum dicoba di alat asli | 10 | Kodenya selesai, tetapi belum pernah dihubungkan ke printer, kamera, atau layar sungguhan |
| Simulasi jalan, sungguhan perlu akun | 8 | Bisa dicoba di usaha contoh; untuk uang atau email sungguhan perlu akun penyedia, dan sambungan ke akun asli belum pernah diuji |
| Sebagian | 2 | Ada yang belum, ditulis di catatan |
| Belum dibuat | 3 | Tidak ada di aplikasi |

**Bukti.** 101 fitur punya uji otomatis. "Dilihat di layar" berarti layarnya dibuka dan diperiksa di browser, tetapi alurnya belum dijaga uji otomatis. "Pesaing" adalah jumlah dari 37 produk yang mengaku punya fitur itu.

## Penjualan

| Fitur | Keadaan | Bukti | Pesaing | Catatan |
|---|---|---|---:|---|
| Jualan saat offline | Jalan | Uji otomatis | 30 | Voucher, kartu hadiah, poin, saldo toko, dan QRIS otomatis tetap perlu internet |
| Scan barcode | Jalan | Uji otomatis | 25 | Scanner USB/Bluetooth yang bekerja seperti papan ketik; pembacaan kode diuji, scanner fisiknya belum |
| Scan lewat kamera | Jalan, belum dicoba di alat asli | Belum diuji | 10 | Perlu https dan izin kamera |
| Harga bebas / barang cepat | Jalan | Dilihat di layar | 9 |  |
| Varian produk | Jalan | Dilihat di layar | 22 |  |
| Modifier / topping | Jalan | Uji otomatis | 17 | Pilihan wajib, batas jumlah, bahan per topping |
| Paket / bundel | Jalan | Uji otomatis | 22 | Stok isi paket ikut berkurang |
| Catatan per barang | Jalan | Dilihat di layar | 14 |  |
| Simpan pesanan | Jalan | Uji otomatis | 19 |  |
| Pisah bill | Jalan | Uji otomatis | 20 |  |
| Gabung bill | Jalan | Uji otomatis | 11 |  |
| Bayar campur metode | Jalan | Uji otomatis | 17 |  |
| Diskon per barang | Jalan | Uji otomatis | 18 |  |
| Diskon per transaksi | Jalan | Uji otomatis | 19 | Melewati batas perlu persetujuan atasan |
| Promo otomatis | Jalan | Uji otomatis | 21 | Persen, potongan, beli X gratis Y, harga paket |
| Voucher / kupon | Jalan | Uji otomatis | 20 | Kuota diuji dengan 6 kasir bersamaan |
| Promo jam tertentu | Jalan | Uji otomatis | 6 |  |
| Harga bertingkat (umum/grosir/ojol) | Jalan | Uji otomatis | 19 | Per kanal atau per tingkat pelanggan |
| Harga grosir per jumlah | Jalan | Uji otomatis | 10 |  |
| Pajak | Jalan | Uji otomatis | 20 | Di luar atau termasuk harga |
| Service charge | Jalan | Uji otomatis | 10 |  |
| Pembulatan | Jalan | Uji otomatis | 8 | Hanya tunai, tampil sebagai baris sendiri |
| Tip | Jalan | Uji otomatis | 9 |  |
| Retur / refund | Jalan | Uji otomatis | 20 | Sebagian atau seluruhnya, uang dan stok kembali |
| Void dengan persetujuan | Jalan | Uji otomatis | 9 | PIN atasan, juga saat offline |
| Tukar barang | Jalan | Uji otomatis | 5 |  |
| Layar pelanggan | Jalan, belum dicoba di alat asli | Dilihat di layar | 16 | Jendela kedua di browser atau aplikasi Windows; monitor kedua belum dicoba |
| Pre-order | Jalan | Dilihat di layar | 5 | Mesin yang sama dengan servis, yang diuji otomatis |
| Uang muka (DP) | Jalan | Uji otomatis | 16 |  |
| Jual tempo / kasbon | Jalan | Uji otomatis | 14 |  |
| Penawaran harga | Jalan | Uji otomatis | 5 | Bisa dicetak A4 dan diubah jadi penjualan |
| Pesan antar / surat jalan | Jalan | Uji otomatis | 17 | Alamat, ongkir, kurir, surat jalan A4 |
| Jual per berat / timbangan | Jalan, belum dicoba di alat asli | Uji otomatis | 10 | Berat dibaca langsung lewat kabel serial, Bluetooth, atau jaringan, dengan pengurangan wadah; juga barcode timbangan. Diuji dengan timbangan tiruan, belum dengan timbangan sungguhan |
| Terima mata uang asing | Jalan | Uji otomatis | 5 | Kurs diisi sendiri, kembalian rupiah |
| Target penjualan | Jalan | Dilihat di layar | 1 |  |

## Pembayaran

| Fitur | Keadaan | Bukti | Pesaing | Catatan |
|---|---|---|---:|---|
| Tunai | Jalan | Uji otomatis | 26 |  |
| QRIS statis / QRIS tanpa jenis | Jalan | Dilihat di layar | 15 | Kasir memastikan sendiri uangnya masuk |
| QRIS dinamis | Simulasi jalan, sungguhan perlu akun | Uji otomatis | 7 | Midtrans atau Xendit. Diuji dengan jawaban tiruan, belum dengan akun asli |
| Kartu / EDC | Simulasi jalan, sungguhan perlu akun | Uji otomatis | 28 | Nilai dikirim ke mesin dan penjualan selesai sendiri lewat Xendit Terminal: perlu akun In-Person Payment dan mesinnya. Mesin bank lain tidak punya sambungan umum, jadi nomor persetujuannya diketik |
| E-wallet | Jalan | Dilihat di layar | 26 | Dicatat kasir, atau lewat QRIS otomatis |
| Transfer bank | Jalan | Dilihat di layar | 12 | Dicatat kasir, dicocokkan dengan mutasi bank |
| Link pembayaran | Simulasi jalan, sungguhan perlu akun | Dilihat di layar | 4 | Midtrans atau Xendit |
| Kartu hadiah | Jalan | Uji otomatis | 12 |  |
| Saldo toko | Jalan | Uji otomatis | 10 |  |

## Struk dan alat

| Fitur | Keadaan | Bukti | Pesaing | Catatan |
|---|---|---|---:|---|
| Printer Bluetooth | Jalan, belum dicoba di alat asli | Belum diuji | 18 | Lewat aplikasi Android |
| Printer USB | Jalan, belum dicoba di alat asli | Belum diuji | 5 | Lewat aplikasi Android atau printer Windows |
| Printer LAN/Wi-Fi | Jalan, belum dicoba di alat asli | Belum diuji | 13 | Lewat aplikasi Android atau Windows |
| Struk WhatsApp | Jalan | Uji otomatis | 14 | Membuka WhatsApp dengan pesan siap kirim, plus tautan struk |
| Struk email | Jalan | Dilihat di layar | 17 | Membuka aplikasi email dengan isi siap kirim |
| Struk bisa diatur | Jalan | Dilihat di layar | 18 | Logo, kepala, kaki, lebar kertas |
| Printer dapur | Jalan, belum dicoba di alat asli | Belum diuji | 19 | Per stasiun dapur |
| Laci kas | Jalan, belum dicoba di alat asli | Belum diuji | 16 | Lewat printer struk |
| Cetak label barcode | Jalan, belum dicoba di alat asli | Dilihat di layar | 11 | Ukuran label diatur, printer label belum dicoba |
| Suara pembayaran masuk | **Sebagian** | Uji otomatis | 3 | HP atau tablet bekas menjadi pengeras suara yang menyebut tiap pembayaran online. Kotak suara milik bank tidak bisa disambungkan karena tidak ada sambungan umumnya |

## Resto dan kafe

| Fitur | Keadaan | Bukti | Pesaing | Catatan |
|---|---|---|---:|---|
| Denah meja | Jalan | Uji otomatis | 20 |  |
| Pesan lewat QR meja | Jalan | Uji otomatis | 21 |  |
| Layar dapur (KDS) | Jalan | Uji otomatis | 18 |  |
| Mode pelayan | Jalan | Dilihat di layar | 10 | Peran pelayan: pesan dan kirim ke dapur, tanpa bayar |
| Nomor antrean | Jalan | Uji otomatis | 9 | Dengan layar antrean bersuara |
| Reservasi | Jalan | Uji otomatis | 13 | Bisa dibuat sendiri oleh pelanggan |
| Urutan sajian (course) | Jalan | Dilihat di layar | 6 |  |
| Jadwal ketersediaan menu | Jalan | Dilihat di layar | 4 | Per hari dan jam |
| Resep / bahan baku | Jalan | Uji otomatis | 21 |  |
| Integrasi GoFood/GrabFood/ShopeeFood | **Belum dibuat** | Belum diuji | 17 | Perlu kerja sama resmi dengan tiap platform. Pesanannya bisa dicatat manual dengan harga dan komisi tiap kanal |
| Kiosk pesan mandiri | Jalan | Dilihat di layar | 12 |  |

## Stok

| Fitur | Keadaan | Bukti | Pesaing | Catatan |
|---|---|---|---:|---|
| Stok berjalan | Jalan | Uji otomatis | 36 | Diuji dengan 6 kasir bersamaan |
| Peringatan stok tipis | Jalan | Dilihat di layar | 25 |  |
| Stok opname | Jalan | Uji otomatis | 25 |  |
| Pembelian (PO) | Jalan | Uji otomatis | 25 | Diterima bertahap |
| Pemasok | Jalan | Uji otomatis | 19 |  |
| Transfer stok | Jalan | Uji otomatis | 19 | Selisih saat diterima tercatat |
| Banyak gudang | Jalan | Uji otomatis | 11 |  |
| Batch dan kedaluwarsa | Jalan | Uji otomatis | 10 | Yang lebih dulu kedaluwarsa keluar dulu |
| Nomor seri / IMEI | Jalan | Uji otomatis | 8 |  |
| Banyak satuan | Jalan | Uji otomatis | 8 |  |
| HPP rata-rata / FIFO | Jalan | Uji otomatis | 18 | Rata-rata atau FIFO, dipilih pemilik. Berganti cara tidak mengubah laporan laba yang lalu |
| Produksi | Jalan | Uji otomatis | 9 |  |
| Barang rusak / terbuang | Jalan | Uji otomatis | 10 |  |
| Konsinyasi | Jalan | Uji otomatis | 1 | Bagi hasil dan pembayaran ke penitip |
| Impor / ekspor Excel | Jalan | Uji otomatis | 15 |  |
| Kartu stok | Jalan | Uji otomatis | 10 |  |

## Pelanggan

| Fitur | Keadaan | Bukti | Pesaing | Catatan |
|---|---|---|---:|---|
| Data pelanggan | Jalan | Uji otomatis | 30 | Termasuk gabung data dan hapus data atas permintaan |
| Poin | Jalan | Uji otomatis | 29 |  |
| Tingkat member | Jalan | Dilihat di layar | 8 |  |
| Pesan promosi | Simulasi jalan, sungguhan perlu akun | Uji otomatis | 14 | Massal dan terjadwal lewat WhatsApp resmi, hanya ke yang mengizinkan, dengan cara berhenti. Perlu akun WhatsApp Business Platform dan template yang disetujui Meta. Satu per satu dari WhatsApp sendiri jalan tanpa akun |
| Piutang pelanggan | Jalan | Uji otomatis | 11 |  |
| Ulasan pelanggan | Jalan | Uji otomatis | 9 |  |
| Promo ulang tahun | Jalan | Uji otomatis | 4 |  |
| Paket prabayar | Jalan | Uji otomatis | 3 |  |

## Karyawan

| Fitur | Keadaan | Bukti | Pesaing | Catatan |
|---|---|---|---:|---|
| Hak akses | Jalan | Uji otomatis | 29 |  |
| Masuk dengan PIN | Jalan | Uji otomatis | 12 |  |
| Shift dan kas laci | Jalan | Uji otomatis | 22 |  |
| Absensi | Jalan | Uji otomatis | 16 | Foto dan jarak dari toko; perlu https |
| Komisi | Jalan | Uji otomatis | 7 |  |
| Gaji | Jalan | Uji otomatis | 4 | Absensi, komisi, tunjangan, PPh 21 (tarif efektif dan hitungan Desember), dan iuran BPJS. Tarif bisa diubah menurut tanggal berlaku. Hanya mencatat, tidak mentransfer gaji atau melapor pajak |
| Catatan aktivitas | Jalan | Uji otomatis | 9 |  |
| Sidik jari / wajah | **Belum dibuat** | Belum diuji | 2 | Diganti absen dengan PIN, foto, dan lokasi |
| Jadwal kerja | Jalan | Dilihat di layar | 9 |  |

## Keuangan

| Fitur | Keadaan | Bukti | Pesaing | Catatan |
|---|---|---|---:|---|
| Pengeluaran | Jalan | Uji otomatis | 21 |  |
| Laba rugi | Jalan | Uji otomatis | 18 |  |
| Neraca dan jurnal | Jalan | Uji otomatis | 17 |  |
| Utang usaha | Jalan | Uji otomatis | 10 |  |
| Laporan pajak | Jalan | Uji otomatis | 10 | Rekap pajak; tidak tersambung ke Coretax atau e-Faktur |
| Faktur / invoice | Jalan | Uji otomatis | 13 | Faktur A4; bukan faktur pajak |
| Rekonsiliasi bank | Jalan | Uji otomatis | 5 | Dari berkas mutasi bank |
| Laporan pencairan / MDR | Jalan | Dilihat di layar | 9 |  |

## Laporan

| Fitur | Keadaan | Bukti | Pesaing | Catatan |
|---|---|---|---:|---|
| Dasbor | Jalan | Uji otomatis | 28 |  |
| Laporan penjualan | Jalan | Uji otomatis | 35 |  |
| Laporan produk | Jalan | Uji otomatis | 26 | Termasuk analisis menu |
| Laporan shift | Jalan | Uji otomatis | 10 |  |
| Laporan per jam | Jalan | Uji otomatis | 10 |  |
| Ekspor laporan | Jalan | Dilihat di layar | 15 | Excel |
| Laporan lewat email | Simulasi jalan, sungguhan perlu akun | Belum diuji | 8 | Ringkasan harian; perlu akun email (SMTP) di server |
| Saran otomatis / AI | Simulasi jalan, sungguhan perlu akun | Uji otomatis | 15 | Saran dari model AI atas angka gabungan 30 hari, perlu kunci API Anthropic. Saran dari aturan tetap jalan tanpa akun |
| Perkiraan penjualan dan stok | Jalan | Uji otomatis | 8 |  |

## Banyak cabang

| Fitur | Keadaan | Bukti | Pesaing | Catatan |
|---|---|---|---:|---|
| Banyak outlet | Jalan | Uji otomatis | 33 |  |
| Waralaba | Jalan | Uji otomatis | 6 | Royalti per outlet |
| Dapur pusat | Jalan | Uji otomatis | 3 | Produksi lalu transfer |
| Produk terpusat | Jalan | Uji otomatis | 15 |  |

## Online

| Fitur | Keadaan | Bukti | Pesaing | Catatan |
|---|---|---|---:|---|
| Toko online | Jalan | Uji otomatis | 22 |  |
| Sinkron marketplace | **Belum dibuat** | Belum diuji | 11 | Shopee, Tokopedia, TikTok Shop perlu izin aplikasi mitra dari tiap platform |
| Link katalog | Jalan | Dilihat di layar | 6 |  |
| API terbuka | Jalan | Uji otomatis | 14 | Kunci API dan webhook, lihat API.md |
| Kurir / pengiriman | Simulasi jalan, sungguhan perlu akun | Uji otomatis | 12 | Ongkir, pesan kurir, dan resi otomatis lewat Biteship, perlu akun bersaldo. Ongkir tetap dan resi yang diketik sendiri jalan tanpa akun |
| Jualan lewat media sosial | **Sebagian** | Uji otomatis | 7 | Katalog untuk Facebook, Instagram, TikTok Ads, dan Google jalan. Balas chat WhatsApp, Instagram, dan Messenger perlu akun Meta. Chat TikTok dan Shopee tidak dibuka untuk aplikasi luar |

## Jasa

| Fitur | Keadaan | Bukti | Pesaing | Catatan |
|---|---|---|---:|---|
| Janji temu | Jalan | Uji otomatis | 5 | Jadwal petugas tidak bisa bertabrakan |
| Lacak servis / laundry | Jalan | Uji otomatis | 7 | Pelanggan melihat tahapnya lewat tautan |
| Pilih petugas per jasa | Jalan | Dilihat di layar | 6 |  |
| Sewa | Jalan | Dilihat di layar | 3 | Mesin yang sama dengan servis, yang diuji otomatis |
| PPOB / pulsa | Simulasi jalan, sungguhan perlu akun | Uji otomatis | 3 | Pulsa, data, token, dan tagihan lewat Digiflazz, perlu akun bersaldo dan alamat IP server didaftarkan |

## Sistem

| Fitur | Keadaan | Bukti | Pesaing | Catatan |
|---|---|---|---:|---|
| Sinkron antarperangkat | Jalan | Uji otomatis | 18 |  |
| Banyak bahasa | Jalan | Uji otomatis | 10 | Indonesia dan Inggris di semua layar, struk, dan pesan server. Email ringkasan dan pesan ke pelanggan tetap berbahasa Indonesia |
| Mode gelap | Jalan | Dilihat di layar | 0 |  |
| Cadangan data | Jalan | Uji otomatis | 9 | Unduh dan pulihkan seluruh data usaha oleh Pemilik, dengan salinan pengaman otomatis |
| Impor data awal | Jalan | Uji otomatis | 11 |  |
| Mode demo | Jalan | Uji otomatis | 1 |  |
| Jalan di jaringan lokal | Jalan, belum dicoba di alat asli | Uji otomatis | 4 | Pesanan sampai ke dapur dan kasir lain lewat Wi-Fi toko saat internet mati, dengan aplikasi Android atau Windows. Diuji di browser dengan jembatan aplikasi Windows, belum di perangkat sungguhan |
