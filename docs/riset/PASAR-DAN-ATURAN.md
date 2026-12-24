# Riset pasar, aturan, API, dan perangkat untuk aplikasi kasir Indonesia

Tanggal baca semua sumber: **2026-12-24**. Sebagian halaman dibaca lewat salinan tersimpan layanan fetch; bila salinannya lebih tua dari beberapa hari, tanggalnya ditulis.

Tanda bukti:
- **[B]** halaman dibuka dan dibaca (lewat ringkasan alat fetch, bukan salinan kata per kata).
- **[S]** hanya terlihat sebagai judul/URL di hasil pencarian; isinya BELUM dibaca.
- **[X]** belum terkonfirmasi; jangan dipakai sebagai fakta sebelum dicek.
- **Saran** = kesimpulan penulis, bukan isi sumber.

---

## 1. Keluhan pengguna

Batas data: listing Play Store hanya menampilkan 3 ulasan per aplikasi dan sering tanpa bintang; App Store menampilkan 10. Jadi ini **contoh keluhan, bukan hitungan statistik**. Pada Olsera dan Luna, ulasan yang tampil semuanya positif.

### Rating dan skala (Play Store kecuali disebut lain)
| Aplikasi | Rating | Ulasan | Unduhan | Sumber |
|---|---|---|---|---|
| Kasir Pintar | 4,8 | 53,4 rb | 1 jt+ | [B, salinan 2026-10-14] https://play.google.com/store/apps/details?id=org.owline.kasirpintar&hl=en_US |
| Kasir Pintar Pro | 4,5 | 12,4 rb | 1 jt+ | [B] https://play.google.com/store/apps/details?id=org.owline.kasirpintarpro&hl=en_US |
| Moka POS | 4,5 (bagian ulasan 4,4) | 12,6 rb | 1 jt+ | [B] https://play.google.com/store/apps/details?id=com.mokapos.android&hl=en&gl=US |
| Moka POS (App Store ID) | 4,7 | ±1,6 rb | - | [B] https://apps.apple.com/id/app/moka-pos-aplikasi-kasir/id955811575?see-all=reviews&platform=iphone |
| majoo (App Store ID) | 4,2 | 737 | - | [B, salinan 2026-12-15] https://apps.apple.com/id/app/aplikasi-kasir-wirausaha-majoo/id1642259472?see-all=reviews&platform=iphone |
| majoo (Play) | tidak tampil | tidak tampil | 100 rb+ | [B, salinan 2026-10-05] https://play.google.com/store/apps/details?id=com.klopos&hl=en&gl=US |
| Qasir | 4,0 (bagian ulasan 3,7) | 32 rb | 1 jt+ | [B] https://play.google.com/store/apps/details?id=com.innovecto.etalastic&hl=en_US |
| Olsera POS | 4,5 | 1,36 rb | 100 rb+ | [B, salinan 2026-10-06] https://play.google.com/store/apps/details?id=com.olserapratama.pos&hl=en_US |
| Youtap POS | 3,5 (bagian ulasan 3,3) | 1,3 rb | 50 rb+ | [B] https://play.google.com/store/apps/details?id=id.youtap.merchant.tablet&hl=en |
| Luna POS | 4,9 (bagian ulasan 4,5) | 1,41 rb | 50 rb+ | [B] https://play.google.com/store/apps/details?id=com.luna.pos |
| iREAP Lite | 4,8 | 4,91 rb | 100 rb+ | [B, salinan 2026-09-27] https://play.google.com/store/apps/details?id=com.sterling.ireap&hl=en |
| iREAP Pro | 4,6 | 1,26 rb | 100 rb+ | [B, salinan 2026-09-26] https://play.google.com/store/apps/details?id=com.sterling.ireappro&hl=en_US |
| Pawoon | tidak tampil | tidak tampil | 100 rb+; update terakhir 13 Agu 2025 | [B] https://play.google.com/store/apps/details?id=com.pawoon.pos&hl=en&gl=US |
| Loyverse (Trustpilot) | 3,1/5 | 106 | - | [B, salinan 2026-10-04] https://uk.trustpilot.com/review/loyverse.com?page=4 |

### Tema A - Data hilang, sinkronisasi, transaksi tidak tercatat
- **Moka**: pemilik 3 outlet di Makassar melapor data dan transaksi sering hilang, laporan email telat berhari-hari. Komentar Des 2024 di halaman yang sama: stok gagal dimuat/terduplikasi, kas sistem tidak cocok dengan hitungan manual. Tidak ada tanggapan perusahaan di halaman itu. [B] https://mediakonsumen.com/2023/03/30/surat-pembaca/aplikasi-moka-sering-bermasalah-tapi-tidak-ditanggapi-tim-support
- **majoo**: data master hilang setelah memasang versi baru padahal sudah bayar 2 tahun (Jan 2024); penjualan kadang tidak tercatat, hapus produk/ubah harga gagal (Mar 2024). [B] App Store majoo di atas
- **Qasir**: stok dua outlet tercampur, transfer antar-outlet tidak selalu tuntas (2021, 92 orang menilai membantu). [B] Play Qasir di atas
- **Moka** (dikutip pihak ketiga yang merupakan pesaing): data kasir dan dashboard tidak sinkron; pesanan GoFood masuk ke POS berjam-jam setelah dibayar. [B, sumber berkepentingan] https://www.hashmicro.com/id/blog/review-aplikasi-moka-pos/
- **iREAP Lite**: cadangan ke Google Drive gagal (Nov 2025). [B] Play iREAP Lite di atas
- **Loyverse**: selama ±3 minggu tidak bisa membuka/menutup shift (Mei 2026). [B] Trustpilot di atas

### Tema B - Aplikasi/login macet saat jam jualan
- **Kasir Pintar**: tidak bisa login lebih dari sejam pada jam buka (Jan 2022, 36 orang). Pengembang menjawab: pemeliharaan server, aplikasi tetap jalan offline, dan **jangan logout sebelum tersambung karena data bisa hilang**. Ulasan 2023: menunda naik ke Pro karena banyak bug. [B] Play Kasir Pintar di atas
- **majoo**: sering error saat memproses pesanan, muncul error baru tiap pembaruan; login menunggu kode OTP dianggap merepotkan (Jan 2024). [B] App Store majoo di atas
- **Qasir**: versi terbaru tidak jalan di Android 11 sehingga tablet lama harus diganti; salah login dua kali terkunci 10 menit (25 Nov 2026). [B] Play Qasir di atas

### Tema C - Harga, fitur dikunci, refund dan aktivasi
- **Moka**: sudah bayar tahunan tetapi akun tidak aktif, refund disetujui lalu dibatalkan (Okt 2020, 111 orang); naik paket mahal dan promo tidak bisa bundel (Jul 2021, 73 orang). [B] Play Moka di atas. E-wallet tidak aktif lebih dari 2 bulan, tidak bisa refund (Feb 2023). [B] https://mediakonsumen.com/2023/02/19/surat-pembaca/pelayanan-moka-pos-yang-tidak-ada-ujungnya
- **Kasir Pintar**: fitur dasar masih ditagih walau sudah Pro (2018, 69 orang) [B] Play Kasir Pintar; plugin tidak bisa dibatalkan (2022, 47 orang) [B] Play Kasir Pintar Pro.
- **Loyverse**: merasa dipaksa bayar bulanan untuk bisa melihat penjualan sendiri (Apr 2025); karyawan dan stok ditagih terpisah. [B] https://www.capterra.com/p/150632/Loyverse-POS/reviews/?page=2
- **iREAP Lite**: usaha kecil bertahan justru karena ada versi gratis (sejak 2018). [B] Play iREAP Lite

### Tema D - Dukungan lambat atau jawaban template
- **majoo**: 4 dari 10 ulasan yang tampil mengeluhkan balasan lambat, bertentangan, atau template. [B] App Store majoo
- **Moka**: nomor dukungan sangat lambat/tidak menjawab. [B] Media Konsumen 2023-03-30 di atas
- **Loyverse**: tidak ada balasan lagi setelah data dikirim (Sep 2026). [B] Trustpilot

### Tema E - QRIS sukses di pelanggan, tidak masuk di kasir
- **iSeller Pay + DANA** (Mar 2023): pelanggan terpotong, POS tidak mencatat, kedua pihak saling lempar; pelanggan akhirnya membayar tunai lagi. [B] https://mediakonsumen.com/2023/03/14/surat-pembaca/pihak-dana-dan-iseller-pay-pos-saling-lempar-tanggung-jawab
- Kasus serupa QRIS DANA, Sep 2026 (penyebab belum jelas). [B] https://mediakonsumen.com/2026/09/09/surat-pembaca/pembayaran-menggunakan-qris-lewat-e-wallet-dana-saldo-terpotong-notifikasi-sukses-namun-merchant-tidak-menerima-uang
- Pencarian situs yang sama memunculkan sedikitnya 7 judul lain bertema sama. [S]

### Tema F - Printer dan struk
- Loyverse: printer Bluetooth tidak terpasang di iPhone (pengulas mengaku salah beli). [B] Capterra di atas
- Youtap: struk membawa merek Youtap, e-menu lemah, wajib verifikasi KTP (Jul 2024). [B] Play Youtap di atas
- Update terakhir Pawoon adalah perbaikan proses cetak gambar. [B] Play Pawoon
- Catatan: di sampel ini printer lebih jarang dikeluhkan daripada data dan dukungan. Bukan bukti bahwa printer tidak bermasalah.

### Tema G - Kemudahan dan kekurangan fitur
- Moka makin rumit tiap update; nomor telepon wajib +62 sehingga pelanggan asing tertolak (2020). [B] Play Moka. Back office diminta berbahasa Indonesia (2021). [B] App Store Moka
- iREAP Lite: diskon otomatis terisi di tiap penjualan (2019). Pengguna iREAP Pro meminta loyalti dan multi-mata uang. [B] Play iREAP
- Loyverse: modal hanya nominal (tidak bisa persen), stok modifier tidak terlacak, tidak ada piutang pelanggan, tidak ada aplikasi Windows, ingin struk WhatsApp dan pengeluaran kas harian. [B] Capterra di atas

**Saran**: (1) simpan transaksi di perangkat dulu, logout/update tidak boleh menghapus antrean; (2) indikator "belum tersinkron: n"; (3) ekspor data selalu gratis; (4) tombol cek status QRIS + status "menunggu", bukan percaya layar pelanggan; (5) PIN kasir offline; (6) dukung Android lama; (7) struk tanpa merek aplikasi.

---

## 2. Perangkat dan platform

| Fakta | Sumber |
|---|---|
| OS ponsel Indonesia Nov 2026: **Android 78,86%**, iOS 21,11% | [B] https://gs.statcounter.com/os-market-share/mobile/indonesia |
| Trafik web Indonesia Nov 2026: desktop 59,8%, ponsel 39,74%, **tablet 0,47%** (berbasis tampilan halaman, bukan jumlah perangkat kasir) | [B] https://gs.statcounter.com/platform-market-share/desktop-mobile-tablet/indonesia |
| Windows desktop Nov 2026: Win10 50,05%, Win11 49,85%, Win7 0,07% | [B] https://gs.statcounter.com/os-version-market-share/windows/desktop/indonesia |
| Pawoon berjalan di tablet/HP **Android** kelas murah sampai mahal; menjual printer Bluetooth (Rp1 jt), Epson TM-T82 **Ethernet** (Rp2,6 jt), laci kas (Rp650 rb) yang terbuka otomatis lewat printer LAN | [B] https://www.pawoon.com/hardware/ |
| Pusat bantuan Kasir Pintar punya artikel printer **Bluetooth, USB, dan Wi-Fi/Ethernet**, untuk Android dan juga **PC/laptop** (hanya judul artikel yang dibaca) | [B] https://help.kasirpintar.co.id/knowledge-base/category/hardware-perangkat-keras |
| iREAP Pro mengklaim 30+ model printer Wi-Fi dan Bluetooth | [B] Play iREAP Pro di atas |
| Artikel Accurate 2026: tablet kasir yang disarankan mayoritas Android kelas ±Rp2 jt; iPad lebih mahal; sebagian aplikasi POS hanya Android | [B] https://accurate.id/aplikasi-kasir/tablet-kasir/ |
| Paket kasir di Tokopedia: tablet Android 10" + printer thermal Bluetooth 58 mm + laci kas; Advan Tab A8 + printer Bluetooth + laci | [S] https://www.tokopedia.com/axelpos/paket-alat-mesin-kasir-android-iware-tablet-android-10inc-printer-thermal-bluetooth-58mm-cash-drawer-4-slot-free-kertas-5-roll |
| Printer 80 mm Bluetooth+USB juga dijual untuk kasir | [S] https://www.tokopedia.com/postechbandung/mini-printer-bluetooth-usb-thermal-eppos-80mm-ep8003ai-original |

**Tidak ditemukan**: survei resmi yang menghitung persentase kasir memakai Android vs Windows vs iPad. Urutan prioritas di bawah adalah kesimpulan dari pasar perangkat dan produk pesaing.

**Saran**: Android (HP + tablet) dulu, lalu web/Windows untuk pemilik dan toko ritel ber-PC; iPad terakhir. Uji 58 mm Bluetooth sebagai jalur utama, 80 mm LAN untuk dapur.

---

## 3. Aturan

### PPN
- Tarif hukum 12%. Barang mewah: 12% x harga jual. Barang/jasa lain: DPP nilai lain = **11/12 x harga jual**, sehingga efektif **11%**. Pajak masukan tetap bisa dikreditkan. [B, salinan 2026-10-27] https://news.ddtc.co.id/berita/nasional/1807939/pmk-terbaru-soal-ppn-12-akhirnya-terbit-begini-perinciannya
- Abstrak resmi PMK 131/2024: tarif 12%, DPP 11/12 dari nilai impor/harga jual/penggantian. [B] https://jdih.kemenkeu.go.id/download/b6655071-d62e-4733-a9e2-72a8b4d233cd/131 Tahun 2024.pdf
- PMK 11/2025: beberapa objek memakai faktor lain (mis. LPG tertentu, hasil tembakau 9,9% x harga jual eceran). [B] https://www.pajak.go.id/sites/default/files/2025-02/SP-4%20PEMERINTAH%20TERBITKAN%20ATURAN%20DPP%20NILAI%20LAIN%20DAN%20BESARAN%20TERTENTU%20PPN.pdf
- Masih dipakai pada 2026: lampiran PMK 24/2026 menghitung 12% x 11/12. [B] https://www.pajak.go.id/sites/default/files/lampiran/Lampiran%20PMK%2024%20Tahun%202026.pdf ; artikel 3 Des 2026 juga menyebut efektif 11%. [B] https://ikpi.or.id/articles/tarif-ppn-tetap-11-kemenkeu-relakan-penerimaan-rp-695-triliun
- Tarif 2027 belum terkonfirmasi. [X]
- Ambang wajib PKP (umumnya disebut omzet Rp4,8 miliar) dan aturan struk pedagang eceran: halaman pajak.go.id gagal dibuka. [X] https://pajak.go.id/id/pengusaha-kena-pajak , https://pajak.go.id/en/node/35148

Contoh (hitungan penulis): harga Rp100.000 belum PPN -> DPP 91.666,67 x 12% = Rp11.000. Harga sudah termasuk PPN: PPN = harga x 11/111.

### PBJT makanan/minuman (dulu "PB1"/pajak restoran)
- Tarif **paling tinggi 10%**, angkanya ditetapkan Perda; dasar = jumlah yang dibayar konsumen; berlaku bila restoran minimal menyediakan penyajian dengan meja, kursi, dsb. (UU 1/2022 Pasal 50, 51, 57, 58). [B] https://peraturan.go.id/files/uu1-2022bt.pdf
- Jakarta: tarif 10%; **diskon mengurangi dasar pajak**. Contoh resmi: pesanan Rp100.000, diskon 20%, service 5% -> 80.000 + 4.000 = 84.000; pajak 8.400; total **92.400**. Bila service dihitung dari harga sebelum diskon: total **93.500**. Kedua cara dicontohkan. [B] https://bapenda.jakarta.go.id/artikel/dasar-pengenaan-pbjt-makanan-dan-minuman-bagaimana-cara-hitungnya
- **Service charge termasuk dasar PBJT** (Pergub DKI 35/2024 Ps. 8). Voucher bernilai rupiah: dasar = nilai tertera (Ps. 3). Bila bon tidak mencantumkan pajak, pembayaran dianggap sudah termasuk pajak (Ps. 9). [B] https://bprd.jakarta.go.id/artikel/ketentuan-dasar-pengenaan-pbjt-pada-pergub-nomor-35-tahun-2024
- PP 35/2023 Ps. 19: dasar = pembayaran yang diterima penyedia; voucher memakai nilai tertera. [B] https://jdih.kemenkeu.go.id/download/06195e1e-c66b-4254-b3b0-877cfa443aa3/35TAHUN2023PP.pdf
- Pengecualian omzet kecil berbeda per daerah; angkanya belum dibaca. [X]

**Saran**: mesin pajak per outlet: jenis (PPN / PBJT / tanpa), tarif bebas, urutan diskon -> service -> pajak, pilihan dasar service sebelum/sesudah diskon, harga termasuk/belum termasuk pajak, baris pajak selalu tercetak di struk. Restoran jangan dikenai PPN dan PBJT sekaligus untuk makanan yang sama (judul DDTC mendukung, isi belum dibaca [S] https://news.ddtc.co.id/ingat-makan-di-restoran-jadi-objek-pajak-daerah-tak-kena-ppn-11-39211).

### QRIS: MDR dan larangan biaya tambahan
**Berubah mulai 1 Oktober 2026** (Siaran Pers BI 28/159/DKom, 17 Agu 2026). Banyak artikel lama sudah usang.

| Merchant | Sampai batas | Di atas batas |
|---|---|---|
| Usaha mikro (UMI) | 0% s.d. Rp500.000 | 0,3% |
| Kecil, menengah, besar | **0% s.d. Rp100.000** | 0,7% |
| Pendidikan | 0% s.d. Rp100.000 | 0,6% |
| SPBU | 0% s.d. Rp100.000 | 0,4% |
| BLU, PSO, G2P, P2G, donasi sosial | 0% | 0% |

[B] https://www.bi.go.id/id/publikasi/ruang-media/cerita-bi/Pages/mdr-QRIS.aspx ; [B] https://www.bi.go.id/en/publikasi/ruang-media/news-release/Pages/sp_2815926.aspx ; [B] https://www.antaranews.com/berita/5697901/bi-perluas-kebijakan-mdr-qris-0-persen-untuk-pelaku-umkm

- MDR ditanggung merchant dan **tidak boleh dibebankan ke konsumen**. [B] halaman BI "mdr-QRIS" di atas. Nomor pasal larangannya tidak ditemukan di bagian PADG 32/2025 yang terbaca. [X]

**Saran**: jangan sediakan biaya tambahan otomatis untuk QRIS; hitung MDR sebagai beban di laporan settlement dengan tabel tarif yang bisa diperbarui.

### Harga dan pembulatan (Permendag 35/M-DAG/PER/7/2013)
- Harga harus menyebut sudah/belum termasuk pajak. Bila memuat pecahan yang tidak beredar, harga **boleh dibulatkan** dengan memperhatikan nominal rupiah yang beredar, dan pembulatan **wajib diinformasikan saat pembayaran**. Bila harga tertera berbeda dari harga saat bayar, yang berlaku **harga terendah**. Sanksi: tiga kali teguran tertulis lalu pencabutan izin untuk yang tidak mencantumkan harga/tidak memakai rupiah. [B] https://peraturan.bpk.go.id/Download/267417/Permendag%20No.%2035%20Tahun%202013.pdf
- Aturan tidak menentukan arah naik/turun; contoh Rp12.765 -> Rp12.800. [B] https://www.hukumonline.com/klinik/a/aturan-tentang-pembulatan-harga-barang-di-supermarket-lt56c7f9f603c79
- Kedua ringkasan berbeda soal nomor pasal pembulatan (6 atau 7); cek naskah sebelum mengutip pasal. [X] Status perubahan/pencabutan aturan ini juga belum dicek. [X]

**Saran**: pembulatan khusus tunai (kelipatan 100/500/1.000; terdekat/bawah/atas), jadi baris sendiri di layar dan struk; QRIS/transfer tidak dibulatkan. Default ke bawah atau terdekat.

### UU PDP (UU 27/2022)
- Wajib punya dasar pemrosesan (persetujuan eksplisit, kontrak, kewajiban hukum, dst.) Ps. 20; beri tahu tujuan, retensi, hak Ps. 21; kebocoran diberitahukan tertulis ke pemilik data dan lembaga **maks. 3 x 24 jam** Ps. 46; denda administratif **maks. 2%** pendapatan/penerimaan tahunan Ps. 57. [B] https://jdih.kemenkeu.go.id/download/46c17b53-4a45-411c-9b76-c6799e5769fc/UU_Nomor_27_Tahun_2022 Perlindungan Data Pribadi.pdf
- Perbaikan data maks. 3 x 24 jam sejak diminta (Ps. 30); wajib merekam kegiatan pemrosesan (Ps. 31); hapus bila diminta (Ps. 8, 43). [B] https://pasal.id/peraturan/uu/uu-no-27-tahun-2022
- Pemroses hanya boleh bertindak atas instruksi pengendali. [B] https://www.hukumonline.com/klinik/a/kewajiban-penting-dalam-uu-pdp-dan-sanksinya-jika-melanggar-lt633abd26570aa

**Saran**: centang persetujuan promo terpisah dari pendaftaran member, ekspor/hapus data pelanggan, log akses, simpan data seminimal mungkin.

---

## 4. API pembayaran dan integrasi

### Midtrans QRIS
- `POST /v2/charge`, `payment_type: qris`, acquirer `gopay` atau ShopeePay; sandbox di api.sandbox.midtrans.com; balasan berisi URL gambar QR. [B] https://docs.midtrans.com/reference/qris
- Khusus POS: panggil dari **backend, bukan perangkat kasir**; `qr_string` bisa dijadikan QR lokal; default kedaluwarsa GoPay 15 menit; serahkan barang hanya bila `settlement`; ada Get Status bila notifikasi tidak datang; refund online POS mati secara default. [B] https://docs.midtrans.com/docs/gopay-qris-pos-integration
- Tanda tangan webhook: `SHA512(order_id + status_code + gross_amount + SignatureSecretKey)`; cek juga status_code 200, fraud ACCEPT, settlement/capture. [B] https://docs.midtrans.com/reference/handle-notifications
- Dokumen kini membedakan **Signature Secret Key** dari Server Key; Server Key tidak boleh ada di frontend/aplikasi. [B] https://docs.midtrans.com/docs/access-keys
- URL notifikasi harus publik; localhost tidak bisa. [B] https://docs.midtrans.com/docs/https-notification-webhooks

### Xendit QRIS
- QR DYNAMIC (sekali bayar) dan STATIC; Rp1.500 - Rp10.000.000; endpoint simulasi untuk mode uji; event `qr.payment`. Ini **dokumen API lama (arsip)**; versi baru memakai Payment Request. [B] https://archive.developers.xendit.co/api-reference/qr-codes/
- Webhook diverifikasi dengan **membandingkan token `x-callback-token`**, bukan hash isi; ulang sampai 6 kali; cegah ganda dengan `payment_id`. [B] https://docs.xendit.co/docs/handling-webhooks

### GoFood / GrabFood / ShopeeFood
| Kanal | Yang ditemukan |
|---|---|
| GoFood | Token didapat lewat onboarding mitra GoBiz [B, pihak ketiga] https://jentic.com/apis/gobiz.co.id/gobiz.md . Spesifikasi teknis Gojek: outlet harus onboarding, client ID/secret dan kunci notifikasi diberikan tim Gojek; `X-Go-Signature` = HMAC-SHA256 isi pesan [B, dokumen lama di HackMD] https://hackmd.io/@Y-t7KwKYRzSDde5tF-0vig/HJXsLh8jB . Ada ketentuan portal pengembang resmi 2022, belum terbaca [S] https://portal-integration.gofoodmerchant.co.id/files/terms-and-condition/gobiz-developer-portal-v01.2022 |
| GrabFood | OAuth2 client credentials, scope `food.partner_api`; cara mendapat kredensial tidak dijelaskan [B, SDK resmi] https://github.com/grab/grabfood-api-sdk-go . Contoh vendor POS: akses portal per proyek, anggota ditambahkan Editor [B, pihak ketiga] https://mosaic-solutions.helpscoutdocs.com/article/98-how-to-use-grab-developer-portal . developer.grab.com menolak akses otomatis, jadi syarat resminya tidak terbaca. |
| ShopeeFood | Tidak ditemukan dokumentasi API publik; yang ada hanya integrasi lewat vendor [B, pihak ketiga] https://klikit.io/id/learn/shopeefood-integration-indonesia |
| Pesaing | Accurate POS menjual GoFood, GrabFood, GrabMart, ShopeeFood sebagai **add-on berkuota** [B] https://accurate.id/pos/fitur/food-delivery-service/ . Jenis pesanan "Ojek Online" majoo hanya **pencatatan manual** [B, salinan 2026-10-22] https://majoo.id/panduan-pengguna/detail/294 |

Kesimpulan: semua bukti mengarah ke **kredensial khusus mitra**, bukan kunci swalayan. Kepastian syarat resmi masih [X].
**Saran**: rilis pertama pakai pencatatan manual per kanal (harga khusus, komisi, nomor pesanan) + impor laporan; siapkan antarmuka adaptor untuk nanti. Jangan mengklaim integrasi otomatis.

### WhatsApp
- wa.me: nomor format internasional tanpa nol depan/kurung/strip, teks awal di-encode URL; pengguna sendiri yang menekan kirim. Contoh persis parameter hilang dari salinan (biasanya `?text=`, [X]). [B] https://faq.whatsapp.com/5913398998672934/?locale=en_US
- Cloud API: tarif **per pesan terkirim** sejak 1 Jul 2025; di luar jendela 24 jam wajib template. **Sejak 1 Okt 2026 pesan utility di dalam jendela layanan juga ditagih**, dan pesan layanan hanya gratis 1.000 per nomor per bulan. Indonesia punya tarif sendiri dan bisa ditagih IDR; angkanya tidak ada di halaman. [B] https://developers.facebook.com/documentation/business-messaging/whatsapp/pricing

**Saran**: struk via wa.me sebagai bawaan gratis; Cloud API opsional dengan kredensial milik toko.

### Marketplace
- Tokopedia: platform API lama digabung ke TikTok Shop Partner Center; perlu akun mitra dan aplikasi di sana. [B] https://developer.tokopedia.com/news/toko-ttspc0
- majoo **menutup integrasi Tokopedia** (17 Des 2025) karena tidak lagi menerima akses/pembaruan API. [B, salinan 2026-09-27] https://majoo.id/blog/detail/pengumumanresmipenyesuaianlayananintegrasitokopediadimajoo
- Shopee Open Platform: perlu akun penjual aktif, syarat berbeda per wilayah (kadang minimal pesanan atau tingkat penjual), Partner ID/Key, ada endpoint uji. [B, dokumentasi Odoo] https://www.odoo.com/documentation/19.0/applications/sales/sales/shopee_connector/setup.html . Syarat resmi Indonesia tidak ditemukan. [X]

---

## 5. Catatan teknis ESC/POS dan cetak

### Lebar kertas
| Kertas | Titik | Font A | Font B | Sumber |
|---|---|---|---|---|
| 58 mm umum (profil POS-5890) | 384 | **32** | 42 | [B] https://python-escpos.readthedocs.io/en/latest/printer_profiles/available-profiles.html |
| 80 mm (Epson TM-T20) | 576 | **48** | 64 | [B] https://www.manualslib.com/manual/820929/Epson-Tm-T20.html?page=23 |
| 80 mm mode 42 kolom | 546 | 42 | 60 | sama |
| 58 mm di Epson TM-T20 | 420 | 35 | 46 | sama (teks sumber sulit dibaca) |

**Saran**: bawaan 32 dan 48 kolom, sediakan pilihan 42 dan angka bebas, plus cetak uji penggaris kolom.

### Perintah inti
- Init `ESC @` (1B 40); rata `ESC a n` (0 kiri, 1 tengah); potong `GS V 66 0`; laci `ESC p m t1 t2`. [B, salinan 2026-10-11] https://download4.epson.biz/sec_pubs/pos/reference_en/escpos/receipt.html
- Laci: `1B 70 m t1 t2`; m=0 pin 2, m=1 pin 5; waktu = nilai x 2 ms; contoh Epson `ESC p 0 60 120`. Laci tersambung lewat printer. [B, salinan 2026-10-23] https://download4.epson.biz/sec_pubs/bs/pdf/ESC_POS_FAQ_00.pdf

### Cetak dari browser
| API | Chrome desktop | Chrome Android | Edge | Firefox | Safari/iOS | Sumber |
|---|---|---|---|---|---|---|
| Web Bluetooth (BLE saja) | 56+ | ya | 79+ | tidak | **tidak** | [B] https://caniuse.com/web-bluetooth |
| WebUSB | 61+ | ya | 79+ | tidak | **tidak** | [B] https://caniuse.com/webusb |
| Web Serial | 89+ | ya | 89+ | 151+ desktop | **tidak** | [B] https://caniuse.com/web-serial |

- Web Bluetooth: wajib HTTPS + sentuhan pengguna, hanya BLE/GATT; untuk Bluetooth Classic dianjurkan Web Serial. [B] https://developer.chrome.com/docs/capabilities/bluetooth
- Web Serial ke Bluetooth Classic (RFCOMM/SPP): Chrome desktop 117+ [B, salinan 2026-10-25] https://developer.chrome.com/blog/serial-over-bluetooth?authuser=0 ; **Chrome Android ±137** (target rilis di pengumuman) [B, salinan 2026-10-26] https://groups.google.com/a/chromium.org/g/blink-dev/c/BqUGCcurReE
- Serial berkabel di Android: target Chrome 148 dan perlu Android 17 + dukungan perangkat, jadi belum bisa diandalkan. [B, salinan 2026-10-06] https://groups.google.com/a/chromium.org/g/blink-dev/c/HBJ-uYFvkpM

### Android native
- Printer Bluetooth Classic memakai soket RFCOMM: `cancelDiscovery()` sebelum `connect()`; `connect()` memblokir (±12 dtk) jadi jalankan di luar thread UI; satu klien per kanal, jadi dua kasir tidak bisa memegang satu printer Bluetooth bersamaan (kesimpulan penulis). [B] https://developer.android.com/develop/connectivity/bluetooth/connect-bluetooth-devices
- UUID SPP yang lazim 00001101-0000-1000-8000-00805F9B34FB: tidak terlihat di halaman yang dibaca. [X, uji di perangkat]
- Android 12+: izin runtime `BLUETOOTH_CONNECT` (perangkat terpasang) dan `BLUETOOTH_SCAN` (mencari, bisa `neverForLocation`). Android 11 ke bawah: `BLUETOOTH` + lokasi untuk pemindaian. [B, salinan 2026-11-23] https://developer.android.com/develop/connectivity/bluetooth/bt-permissions?hl=en
- BLE memakai GATT (service/characteristic), jalur kode terpisah dari SPP; UUID GATT printer berbeda per merek belum diriset. [X]

**Saran**: aplikasi web saja bisa mencetak di Chrome Android/desktop tetapi **tidak di iPhone/iPad**. Pembungkus Android native memberi jalur paling pasti untuk printer 58 mm Bluetooth. Selalu sediakan cadangan: cetak lewat dialog sistem, PDF, dan struk WhatsApp.

---

## 6. Halaman yang tidak terbaca
- Gagal di situsnya: pajak.go.id (artikel PMK 131, PKP, node 114038), App Store Pawoon, majoo panduan 648, DDTC proyeksi 2027.
- Menolak akses otomatis: developer.grab.com. Hanya JavaScript: help.grab.com. Biner tak terbaca: buku saku PBJT Bapenda Jakarta.
- Kuota fetch bersama habis (HTTP 403 dari proxy, bukan ditolak situs): ketentuan portal pengembang GoBiz, bantuan Moka-GoBiz (https://help.mokapos.com/cara-mengintegrasikan-moka-dengan-gobiz), pajak.go.id node 64443 dan 35148, Bisnis.com larangan surcharge QRIS, Capterra Loyverse hal. 3, Tokopedia developer console. Layak dicoba lagi nanti, mulai dari GoBiz.
- Tidak ada keluhan yang ditemukan untuk Olsera, Luna, dan Pawoon; iSeller hanya satu kasus pembayaran.
