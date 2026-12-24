# Kasir Vibetool

Aplikasi kasir untuk toko, resto, dan usaha jasa. Tetap bisa berjualan saat internet mati, dan jalan di HP Android, tablet, serta PC.

![Layar kasir](docs/gambar/kasir.jpg)

| Meja | Dapur | Ringkasan |
|---|---|---|
| ![Meja](docs/gambar/meja.jpg) | ![Dapur](docs/gambar/dapur.jpg) | ![Ringkasan](docs/gambar/ringkasan.jpg) |

## Isi repo

| Folder | Isi |
|---|---|
| `web/` | Aplikasi kasir dan kantor (React, TypeScript, bisa dipasang sebagai aplikasi) |
| `server/` | Pusat data (Laravel 13, MySQL atau SQLite) |
| `android/` | Aplikasi Android (Kotlin) untuk printer Bluetooth, USB, dan jaringan |
| `desktop/` | Aplikasi Windows (Electron) untuk printer Windows dan jaringan |
| `docs/` | [Keadaan tiap fitur](docs/FITUR.md), [rancangan](docs/RANCANGAN.md), [API](docs/API.md), [matriks 37 pesaing](docs/riset/MATRIKS.md), [riset pasar dan aturan](docs/riset/PASAR-DAN-ATURAN.md) |

## Yang sudah dan belum

Semua fitur dari 37 pesaing yang dibaca sudah dicocokkan satu per satu. Daftar lengkapnya, termasuk yang baru sebagian atau belum dibuat, ada di [docs/FITUR.md](docs/FITUR.md).

**Belum pernah dicoba dengan alat atau akun sungguhan:** printer struk, printer dapur, printer label, laci kas, timbangan, mesin EDC, jaringan lokal antarperangkat, kamera sebagai scanner, layar pelanggan di monitor kedua, serta akun Midtrans, Xendit, Digiflazz, Biteship, Meta, dan Anthropic. Cobalah dulu sebelum dipakai berjualan.

**Belum dibuat:** sambungan otomatis GoFood, GrabFood, dan ShopeeFood, sinkron marketplace, serta absen sidik jari atau wajah.

## Coba di komputer sendiri

Perlu PHP 8.3 (ekstensi `pdo_sqlite`, `mbstring`, `bcmath`, `gd`), Composer, dan Node.js 22.

```bash
cd web
npm ci
npm run build

cd ../server
composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate
php artisan serve
```

Buka http://localhost:8000. Tekan **Kafe**, **Toko**, atau **Jasa** untuk masuk ke usaha contoh yang sudah berisi data. PIN semua orang di usaha contoh: `482915`. Pembayaran digital di usaha contoh hanya simulasi, dan simulasi itu tidak bisa dipakai di usaha sungguhan.

Untuk mengubah tampilan, jalankan `npm run dev` di `web/` sambil server menyala.

## Pasang di hosting

Cukup shared hosting dengan PHP 8.3, MySQL 8 atau MariaDB 10.6 ke atas, SSH, dan **https**. Tanpa https, mode offline dan kamera tidak jalan.

1. Buka tab **Actions** di GitHub, pilih hasil terbaru yang hijau, lalu unduh `kasir-vibetool-hosting`. Isinya sudah siap pakai, tidak perlu Composer atau Node di hosting. Bisa juga dirakit sendiri dengan `sh tools/rakit-hosting.sh folder-tujuan` setelah `npm run build`.
2. Unggah isinya ke hosting. Lebih baik arahkan domain ke folder `public/`. Bila tidak bisa, taruh semuanya di `public_html`; berkas `.htaccess` yang ada sudah mengarahkan pengunjung ke `public/`.
3. Buat basis data MySQL kosong di panel hosting.
4. Lewat SSH di folder itu:

   ```bash
   cp .env.example .env
   nano .env
   php artisan key:generate
   php artisan migrate --force
   php artisan optimize
   ```

   Yang wajib diisi di `.env`: `APP_URL` (alamat https Anda), `DB_CONNECTION=mysql`, `DB_HOST`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`.
5. Pasang cron tiap menit. Ini yang mengecek pembayaran online dan pembelian pulsa yang belum ada kabarnya, mengirim promosi terjadwal, mengirim webhook dan ringkasan harian, serta menghapus usaha contoh yang sudah lama:

   ```
   * * * * * cd /alamat/folder && php artisan schedule:run > /dev/null 2>&1
   ```
6. Buka situsnya, daftar sebagai pemilik, lalu ubah `ALLOW_REGISTER=false` di `.env` dan jalankan `php artisan optimize` lagi supaya orang lain tidak bisa mendaftar. Isi `ALLOW_DEMO=false` bila tombol usaha contoh tidak diperlukan.

**Simpan `APP_KEY` di tempat aman.** Kunci pembayaran dan PIN disandikan dengannya. Bila hilang, semuanya harus diisi ulang.

**Memperbarui:** cadangkan basis data, unggah paket baru tanpa menimpa `.env` dan `storage/`, lalu jalankan `php artisan migrate --force && php artisan optimize`.

**Cadangan:** pakai cadangan basis data dari panel hosting secara rutin. Selain itu, Pemilik bisa mengunduh seluruh data usahanya di Pengaturan, Data, lalu memulihkannya di sana, juga ke server lain. Pemulihan meminta kata sandi dan nama usaha, menyimpan keadaan terakhir lebih dulu, dan tidak menyentuh usaha lain di server yang sama. Sebelum memulihkan, pastikan semua kasir sudah mengirim catatannya. Bila berkasnya besar, naikkan `upload_max_filesize` dan `post_max_size` di pengaturan PHP hosting.

## Mulai berjualan

1. **Produk:** tambah satu per satu, atau impor dari Excel.
2. **Pengaturan:** isi pajak, service, pembulatan, struk, dan cara pembayaran.
3. **Karyawan:** beri tiap orang peran dan PIN. Peran yang tersedia: Pemilik, Manajer, Kasir, Pelayan, Dapur, Gudang, Akuntan, dan bisa diubah.
4. **Perangkat:** buat kode di Pengaturan, Perangkat, lalu masukkan di HP atau PC kasir. Kode berlaku 1 jam.
5. **Kasir:** masuk dengan PIN, buka shift dengan menghitung uang di laci, lalu berjualan. Tekan F2 untuk mencari barang.

Saat internet mati, penjualan disimpan di perangkat dan dikirim sendiri setelah tersambung. Yang belum terkirim terlihat di atas layar. Jangan menghapus data browser atau aplikasi sebelum angkanya nol. Voucher, kartu hadiah, poin, saldo toko, dan QRIS otomatis perlu internet, karena saldonya bisa dipakai di perangkat lain pada saat yang sama.

Bila server menolak sebuah catatan, misalnya karena orangnya sudah tidak punya hak, catatannya tetap ada di Riwayat, Perlu ditinjau.

## Aplikasi Android dan Windows

Unduh dari tab **Actions**: `kasir-vibetool-android-uji` (APK) atau `kasir-vibetool-windows` (pemasang). Saat pertama dibuka, isi alamat situs Anda.

Dua-duanya versi uji tanpa tanda tangan penerbit, jadi Android dan Windows akan memberi peringatan saat memasang. Untuk Play Store, buat kunci tanda tangan sendiri dan isi `KASIR_KEYSTORE`, `KASIR_KEYSTORE_PASSWORD`, `KASIR_KEY_ALIAS`, dan `KASIR_KEY_PASSWORD` sebagai variabel lingkungan, lalu jalankan `./gradlew bundleRelease` di `android/`. Jangan simpan kuncinya di repo.

Di iPhone, iPad, dan Mac, buka lewat browser lalu tambahkan ke layar utama. Cetak langsung ke printer Bluetooth tidak bisa di sana; pakai struk WhatsApp atau dialog cetak.

## Printer

Buka Pengaturan, Printer di perangkat kasir, tambahkan printer, lalu tekan **Cetak tes**.

| Sambungan | Android | Windows | Chrome/Edge |
|---|---|---|---|
| Bluetooth biasa | Ya, pasangkan dulu di Android | Lewat printer Windows | Lewat port serial |
| USB | Ya | Lewat printer Windows | Ya |
| LAN atau Wi-Fi (port 9100) | Ya | Ya | Tidak bisa |
| Printer bawaan dan A4 | Ya | Ya | Ya |

Laci kas dibuka lewat printer struk yang tersambung ke laci.

## Pembayaran online

QRIS otomatis dan tautan bayar perlu akun Midtrans atau Xendit milik Anda. Isi kuncinya di Pengaturan, Pembayaran, lalu salin alamat webhook yang ditampilkan ke dasbor penyedia. Pakai mode uji coba dulu. Kunci disimpan tersandi di server dan tidak pernah dikirim ke perangkat kasir. Transaksi baru dianggap lunas setelah penyedia menjawab lunas. Uang yang masuk setelah tagihannya diubah atau ditutup muncul sebagai peringatan di Aktivitas supaya bisa dikembalikan.

## Layanan lain

Semuanya memakai akun Anda sendiri dan mati sampai Anda mengisinya. Kuncinya diisi di Pengaturan, Layanan (EDC di Pengaturan, Pembayaran), disimpan tersandi, dan alamat webhook yang harus dipasang ditampilkan di sana. Di usaha contoh semuanya bisa dicoba dengan simulasi.

| Layanan | Yang Anda perlukan | Catatan |
|---|---|---|
| Mesin EDC | Akun Xendit In-Person Payment dan mesinnya | Isi nomor terminal per kasir di Pengaturan, Perangkat |
| Pulsa, token, tagihan | Akun Digiflazz bersaldo, IP server didaftarkan | Pembelian memotong saldo Anda. Harga di bawah modal ditolak |
| Ongkir dan kurir | Akun Biteship bersaldo, kode pos dan telepon toko | Kurir baru dipesan setelah pegawai menekan tombolnya |
| Promosi dan chat | WhatsApp Business Platform; Instagram dan Messenger bila perlu | Meta menagih tiap pesan promosi. Hanya ke pelanggan yang mengizinkan, dan template harus punya cara berhenti |
| Saran AI | Kunci API Anthropic | Yang dikirim hanya angka gabungan dan nama barang. Penyedia menyimpan permintaan paling lama 30 hari |

Gaji: status PTKP, jenis pegawai, dan kepesertaan BPJS diisi di Karyawan, Gaji. Tarif beserta sumbernya ada di tab yang sama dan bisa ditambah saat aturannya berubah. Aplikasi hanya menghitung dan mencatat; menyetor dan melapor tetap Anda lakukan sendiri. Cocokkan hasil bulan pertama dengan petugas pajak Anda.

## Timbangan dan jaringan lokal

Timbangan disambungkan di Pengaturan, Printer dan alat. Di Chrome atau Edge lewat kabel serial; di aplikasi Android dan Windows juga lewat Bluetooth atau jaringan.

Supaya pesanan tetap sampai ke dapur saat internet mati, pasang aplikasi Android atau Windows di tiap perangkat, lalu jadikan satu perangkat sebagai penghubung di halaman yang sama. Isinya disandikan dengan kunci usaha Anda. Semua catatan tetap dikirim ke server begitu internet kembali.

## Uji

```bash
cd server && vendor/bin/phpunit
cd web && npm run typecheck && npx vitest run
cd web && npm run build && npx playwright install chromium && npx playwright test
cd desktop && npm ci && npm test
cd android && ./gradlew testDebugUnitTest
```

GitHub menjalankan semuanya setiap ada perubahan, di SQLite dan MySQL, termasuk uji enam kasir yang menjual barang yang sama bersamaan. Mesin hitung di kasir dan di server diuji dengan contoh yang sama di `shared/`.

Tulisan baru di layar harus ada di `web/src/i18n/en.txt`. Jalankan `node tools/kamus.mjs` untuk melihat yang belum.

Setelah mengubah fitur, perbarui `docs/riset/keadaan.txt` lalu jalankan `python3 tools/buat_fitur.py`.
