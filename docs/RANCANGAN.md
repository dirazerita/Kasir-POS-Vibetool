# Rancangan aplikasi

Dibuat dari [matriks 37 pesaing](riset/MATRIKS.md) dan [riset pasar, aturan, dan API](riset/PASAR-DAN-ATURAN.md). Keadaan tiap fitur ada di [FITUR.md](FITUR.md).

## Bentuk aplikasi dan alasannya

| Bagian | Teknologi | Untuk siapa |
|---|---|---|
| `web/` aplikasi kasir dan kantor | React + TypeScript, PWA, data lokal di IndexedDB | Kasir, pelayan, dapur, pemilik, di HP, tablet, dan PC |
| `server/` pusat data | Laravel, MySQL/MariaDB (SQLite untuk coba) | Bisa dipasang di shared hosting biasa atau PC toko |
| `android/` | Kotlin, membungkus aplikasi web | Printer Bluetooth, USB, LAN, dan laci kas di Android |
| `desktop/` | Electron | Kasir ber-PC Windows, printer LAN dan printer Windows |

Alasan: 78,86% ponsel di Indonesia memakai Android, sebagian besar pesaing lokal jalan di Android, dan pemilik membuka laporan dari komputer. Satu aplikasi web yang dibungkus membuat fitur sama di semua perangkat, bukan "ada di Android tetapi tidak di Windows". Safari di iPhone/iPad tidak punya akses printer dari web, jadi di sana struk lewat WhatsApp atau dialog cetak sistem.

## Celah pesaing yang dijadikan pegangan

1. **Data hilang atau tidak sinkron** (dikeluhkan di Moka, majoo, Qasir). Transaksi ditulis ke perangkat dulu, antrean terlihat di layar, keluar akun ditolak selama antrean belum kosong, dan nomor unik mencegah transaksi ganda.
2. **Fitur dikunci per paket dan per integrasi.** Di sini semua fitur ada dalam satu aplikasi.
3. **QRIS sukses di pelanggan, tidak masuk di kasir.** QRIS dinamis punya status menunggu dan tombol cek status; hanya jawaban penyedia pembayaran yang bisa menandainya lunas.
4. **Void dan refund gampang disalahgunakan.** Persetujuan atasan dibuktikan secara kriptografi, juga saat offline, dan semua masuk catatan audit.
5. **Resto dan toko dan jasa terpisah aplikasinya.** Satu mesin, menunya menyesuaikan jenis usaha.
6. **Struk membawa merek aplikasi.** Di sini tidak.

## Aturan uang

- Semua uang bilangan bulat rupiah, jumlah barang dalam per-seribu (0,250 kg = 250), persen dalam basis poin. Tidak ada pecahan desimal di perhitungan.
- Urutan: harga x jumlah -> diskon barang dan promo -> diskon transaksi, voucher, poin (dibagi rata ke barang, sisa pembulatan dibagi pasti) -> service charge -> pajak -> ongkir -> tip -> pembulatan tunai.
- Pajak bisa di luar atau sudah termasuk harga. PPN 12% x 11/12 ditulis sebagai tarif efektif 11%. PBJT dihitung dari harga sesudah diskon ditambah service.
- Pembulatan hanya untuk tunai, selalu jadi baris sendiri di struk (kewajiban Permendag 35/2013).
- MDR QRIS dicatat sebagai beban toko, tidak pernah ditagihkan ke pelanggan.
- Mesin hitung ada dua, TypeScript (kasir) dan PHP (server). Keduanya diuji dengan berkas contoh yang sama di `shared/uji-hitung.json`, dan server menolak transaksi yang hitungannya salah.

## Offline dan sinkron

- Kasir menulis **operasi** (`sale.create`, `order.put`, `sale.void`, `sale.refund`, `shift.open`, `shift.close`, `cash.move`, `customer.create`) ke antrean lokal, dengan nomor UUID. Server menyimpan nomor itu di kolom unik; kiriman ulang mendapat jawaban yang sama tanpa diproses lagi.
- Tiap baris data di server punya nomor revisi naik per usaha. Perangkat menarik "semua yang revisinya di atas N".
- Pesanan terbuka digabung per baris barang, jadi dua pelayan yang menambah pesanan di meja yang sama tidak saling menimpa.
- Voucher, kartu hadiah, saldo, poin, dan QRIS dinamis wajib online, karena saldo yang sama bisa dipakai di dua perangkat.
- Bila server menolak satu operasi, transaksi tetap ada di perangkat dan muncul di "Perlu ditinjau". Tidak ada yang dibuang diam-diam.
- Bila server terganggu di tengah kiriman, sisanya ditahan supaya urutannya tetap: tutup shift tidak pernah mendahului penjualannya. Catatan yang gagal 15 kali ditandai untuk ditinjau, bukan dicoba selamanya.

## Stok

Stok adalah buku mutasi (`stock_movements`). Angka stok diubah dengan penambahan di database dalam satu transaksi dengan mutasinya, bukan "baca, hitung, tulis", jadi beberapa kasir sekaligus tidak saling menimpa. Tiap mutasi punya kunci unik. HPP memakai rata-rata bergerak per outlet, atau FIFO dari `stock_layers` bila pemilik memilihnya. Cara baru hanya berlaku untuk mutasi berikutnya; mutasi dan jurnal lama tidak dihitung ulang.

## Hak akses dan persetujuan

- Perangkat didaftarkan sekali oleh pemilik/manajer; kasir berganti dengan PIN 6 angka, juga saat offline.
- PIN diubah menjadi kunci (PBKDF2). Perangkat hanya menyimpan sidik dari kunci itu untuk mencocokkan, server menyimpan kuncinya terenkripsi.
- Tiap operasi ditandatangani (HMAC) dengan kunci pelakunya. Void, refund, dan diskon besar butuh tanda tangan atasan. Server memeriksa keduanya beserta hak aksesnya.
- Batas yang diketahui: orang yang menguasai perangkat dan paham teknis bisa menebak PIN 6 angka dari sidik yang tersimpan. Cabut perangkat hilang dari Pengaturan > Perangkat.

## Pembayaran

- Adaptor Midtrans dan Xendit dipanggil dari server. Kunci disimpan terenkripsi per usaha.
- Webhook diperiksa tanda tangannya, lalu statusnya ditanyakan lagi ke penyedia sebelum dianggap lunas.
- Gateway demo **hanya** bisa dipakai usaha yang dibuat sebagai demo. Pemeriksaan ada di tiga tempat: saat dibuat, saat dilunasi, dan saat transaksi ditutup.

## Layanan luar

- Penyedia dipanggil dari server di luar transaksi database. PPOB, kurir, EDC, WhatsApp, dan AI masing-masing punya mode simulasi yang hanya jalan di usaha contoh, dan mode uji penyedia tidak bisa menyelesaikan penjualan sungguhan.
- PPOB: penjualan disimpan lunas dulu, baru dibeli dengan nomor rujukan tetap per baris. Bila jawabannya putus, langkah berikutnya bertanya, tidak membeli lagi.
- Kurir: percobaan yang putus diulang dengan nomor rujukan yang sama.
- Promosi: izin diperiksa lagi sesaat sebelum tiap pesan. Kiriman yang terputus tidak diulang. Penolakan tertentu dari Meta menjeda seluruh promosi.
- Webhook diperiksa tanda tangannya dan boleh datang dobel atau terbalik urutannya.
- Pemulihan cadangan menulis ulang data usaha itu saja dalam satu transaksi, menaikkan `epoch` supaya perangkat mengambil ulang datanya, dan tidak pernah menghidupkan lagi pembelian, promosi, atau izin promosi yang sudah berhenti.

## Jaringan lokal

Satu perangkat dengan aplikasi Android atau Windows menjadi penghubung (TCP). Pesanan dikirim ke sana dalam keadaan tersandi dan bertanda (HMAC-SHA256 dengan kunci outlet, karena enkripsi bawaan browser hanya ada di https) dan ditampilkan di perangkat lain. Server tetap satu-satunya pusat data: tiap perangkat mengirim catatannya sendiri begitu internet kembali.

## Model data

`businesses` > `outlets`, `roles`, `users`, `devices`.
Produk: `products` (varian = produk anak; harga bertingkat, satuan, dan resep/isi paket disimpan di kolom JSON `prices`, `units`, `components`), `categories`, `price_levels`, `modifier_groups`, `stations`.
Stok: `stocks`, `stock_movements`, `stock_batches`, `serials`, `purchases`, `stock_docs` (transfer, opname, rusak, produksi, konsinyasi).
Penjualan: `orders`, `order_items`, `payments`, `refunds`, `payment_intents`, `shifts`, `cash_moves`, `promos`, `vouchers`, `gift_cards`.
Pelanggan: `customers`, `customer_tiers`, `customer_ledger`, `customer_packages`, `feedbacks`.
Karyawan: `attendances`, `work_schedules`, `payrolls`, `sales_targets`.
Keuangan: `accounts`, `journals`, `journal_lines`, `expenses`, `bank_lines`, `pay_profiles`, `rate_tables`.
Layanan luar: `ppob_tx`, `shipments`, `broadcasts`, `broadcast_items`, `chats`, `chat_messages`.
Lain: `dining_tables`, `bookings`, `sync_ops`, `audit_logs`, `api_keys`, `webhooks`.

## Urutan pembangunan

1. Inti: akun, perangkat, PIN, produk, kasir offline, pembayaran, stok, shift, struk, laporan.
2. Pengendalian: void, refund, tukar, audit, opname, pembelian, transfer.
3. Pelanggan dan promo: poin, tingkat, piutang, voucher, promo, kartu hadiah, paket.
4. Resto: meja, dapur, QR meja, kiosk, antrean, reservasi, resep.
5. Jasa: servis/laundry, janji temu, sewa.
6. Karyawan dan keuangan: absensi, jadwal, komisi, gaji, pengeluaran, jurnal, rekonsiliasi.
7. Online dan sambungan: toko online, API, webhook, pembayaran online.
8. Pembungkus Android dan Windows.
