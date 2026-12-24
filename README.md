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

**Belum pernah dicoba dengan alat atau akun sungguhan:** printer struk, printer dapur, printer label, laci kas, kamera sebagai scanner, layar pelanggan di monitor kedua, serta akun Midtrans dan Xendit. Cobalah dulu sebelum dipakai berjualan.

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
5. Pasang cron tiap menit. Ini yang mengecek pembayaran online yang belum ada kabarnya, mengirim webhook dan ringkasan harian, serta menghapus usaha contoh yang sudah lama:

   ```
   * * * * * cd /alamat/folder && php artisan schedule:run > /dev/null 2>&1
   ```
6. Buka situsnya, daftar sebagai pemilik, lalu ubah `ALLOW_REGISTER=false` di `.env` dan jalankan `php artisan optimize` lagi supaya orang lain tidak bisa mendaftar. Isi `ALLOW_DEMO=false` bila tombol usaha contoh tidak diperlukan.

**Simpan `APP_KEY` di tempat aman.** Kunci pembayaran dan PIN disandikan dengannya. Bila hilang, semuanya harus diisi ulang.

**Memperbarui:** cadangkan basis data, unggah paket baru tanpa menimpa `.env` dan `storage/`, lalu jalankan `php artisan migrate --force && php artisan optimize`.

**Cadangan:** pakai cadangan basis data dari panel hosting secara rutin. Tombol unduh di Pengaturan, Data berguna untuk menyimpan salinan, tetapi belum bisa dipulihkan lewat aplikasi.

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

## Uji

```bash
cd server && vendor/bin/phpunit
cd web && npx tsc --noEmit && npx vitest run
cd web && npm run build && npx playwright install chromium && npx playwright test
cd desktop && npm ci && npm test
cd android && ./gradlew testDebugUnitTest
```

GitHub menjalankan semuanya setiap ada perubahan, di SQLite dan MySQL, termasuk uji enam kasir yang menjual barang yang sama bersamaan. Mesin hitung di kasir dan di server diuji dengan contoh yang sama di `shared/`.

Setelah mengubah fitur, perbarui `docs/riset/keadaan.txt` lalu jalankan `python3 tools/buat_fitur.py`.
