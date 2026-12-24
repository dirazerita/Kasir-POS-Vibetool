# API dan webhook

Untuk menyambungkan Kasir Vibetool dengan sistem lain, misalnya situs toko atau aplikasi akuntansi.

## Kunci

Buat di **Pengaturan, API dan webhook**. Kunci hanya ditampilkan sekali. Ada dua jenis: baca saja, atau baca dan tulis. Hapus kunci bila bocor.

Kirim di setiap permintaan:

```
Authorization: Bearer kv_xxxxxxxx
Accept: application/json
```

Batasnya 600 permintaan per menit. Kesalahan dijawab dengan `{"message": "..."}` dan kode 401 (kunci salah), 403 (tidak punya izin), atau 422 (isi tidak sah).

## Satuan

- Uang: bilangan bulat rupiah.
- `qty_m`: jumlah dikali 1.000. `1500` berarti 1,5.
- Waktu: ISO 8601 UTC. `business_date`: tanggal usaha di zona waktu outlet.

## Membaca

| Alamat | Saringan |
|---|---|
| `GET /api/v1/outlets` | |
| `GET /api/v1/products` | `sku`, `barcode` |
| `GET /api/v1/stock` | `outlet_id`, `product_id` |
| `GET /api/v1/orders` | `status` (`buka`, `selesai`, `void`, `batal`), `from`, `to` (`2026-12-24`) |
| `GET /api/v1/customers` | |

Semua daftar kecuali outlet memakai `page` dan `limit` (paling banyak 200), dan menjawab `{"data": [...], "page": 1, "pages": 3, "total": 120}`.

## Membuat pesanan

`POST /api/v1/orders`, perlu kunci tulis.

```json
{
  "outlet_id": "id outlet",
  "channel": "online",
  "name": "Nama pemesan",
  "phone": "081234567890",
  "address": "Alamat antar, boleh kosong",
  "note": "Catatan, boleh kosong",
  "items": [
    { "product_id": "id produk", "qty": 2, "modifier_ids": ["id pilihan"], "note": "tanpa gula" }
  ]
}
```

Jawaban 201: `{"id": "...", "no": "...", "total": 24000, "token": "..."}`. Halaman lacak dan bayar untuk pembeli ada di `/s/{token}`.

Harga selalu diambil dari server; harga di dalam kiriman diabaikan. Pesanan masuk sebagai belum dibayar dan muncul di layar Pesanan. Produk harus aktif dan boleh dijual online.

**Mengirim ulang permintaan ini membuat pesanan baru.** Bila jawabannya tidak sampai, periksa dulu daftar pesanan sebelum mengirim lagi.

## Webhook

Server mengirim `POST` ke alamat https Anda saat sesuatu terjadi:

| Kejadian | Isi `data` |
|---|---|
| `penjualan.selesai` | `id`, `no`, `total`, `outlet_id`, `sold_at` |
| `penjualan.void` | `id`, `no`, `total`, `reason` |
| `penjualan.refund` | `id`, `order_no`, `amount`, `reason` |
| `pesanan.baru` | `id`, `no`, `channel`, `total` |
| `stok.tipis` | `product_id`, `name`, `outlet_id`, `qty` |
| `shift.tutup` | `id`, `difference`, `sales` |

Kiriman yang gagal dicoba lagi sampai 8 kali dengan jeda yang makin panjang, jadi kejadian yang sama bisa sampai lebih dari sekali. Webhook dikirim oleh tugas terjadwal; pastikan cron di [README](../README.md) terpasang.

Periksa tanda tangannya sebelum memakai isinya. `X-Kasir-Signature` adalah HMAC SHA-256 dari badan mentah dengan rahasia webhook:

```php
$badan = file_get_contents('php://input');
$sah = hash_equals(hash_hmac('sha256', $badan, $rahasia), $_SERVER['HTTP_X_KASIR_SIGNATURE'] ?? '');
```

## Katalog

`GET /toko/{alamat-toko}/katalog.csv` berisi barang yang dijual online dan punya foto, untuk Commerce Manager. Tambahkan `?untuk=tiktok` atau `?untuk=google` untuk bentuk yang diminta keduanya. Tidak perlu kunci, dan hanya tersedia selama toko online dibuka.

## Webhook dari penyedia

Alamat ini dipasang di dasbor penyedia. Alamat lengkapnya ditampilkan di Pengaturan.

| Alamat | Pemeriksaan |
|---|---|
| `/api/hook/midtrans/{usaha}`, `/api/hook/xendit/{usaha}`, `/api/hook/xendit_edc/{usaha}` | Tanda tangan atau token, lalu statusnya ditanyakan lagi ke penyedia |
| `/api/hook/digiflazz/{usaha}` | `X-Hub-Signature` (HMAC SHA-1) dengan secret webhook |
| `/api/hook/biteship/{usaha}` | Header `X-Kasir-Kunci` yang Anda buat sendiri |
| `/api/hook/meta/{usaha}` | `X-Hub-Signature-256` (HMAC SHA-256) dengan App Secret |
