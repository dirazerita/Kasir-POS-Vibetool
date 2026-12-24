<?php

/*
 * Tarif resmi untuk gaji. Tiap baris punya tanggal mulai berlaku dan sumber. Pemilik bisa menambah baris baru
 * dari aplikasi tanpa menunggu pembaruan kode. Tarif ditulis dalam per sejuta (ppm): 0,25% = 2500.
 * Dibaca 24 Desember 2026.
 */
$pp58 = 'PP 58/2023, https://www.pajak.go.id/sites/default/files/lampiran/Lampiran%20PP58TAHUN2023.pdf';
$ter = fn (string $s) => array_map(function ($x) { [$b, $r] = explode(':', $x); return [$b === '*' ? null : (int) ((float) $b * 1000), (int) round((float) $r * 10000)]; }, explode(' ', $s));

return [
    // [batas atas bruto sebulan, tarif]; pajak = tarif x seluruh bruto
    ['kind' => 'ter', 'effective_on' => '2024-01-01', 'source' => $pp58, 'data' => [
        'A' => $ter('5400:0 5650:0.25 5950:0.5 6300:0.75 6750:1 7500:1.25 8550:1.5 9650:1.75 10050:2 10350:2.25 10700:2.5 11050:3 11600:3.5 12500:4 13750:5 15100:6 16950:7 19750:8 24150:9 26450:10 28000:11 30050:12 32400:13 35400:14 39100:15 43850:16 47800:17 51400:18 56300:19 62200:20 68600:21 77500:22 89000:23 103000:24 125000:25 157000:26 206000:27 337000:28 454000:29 550000:30 695000:31 910000:32 1400000:33 *:34'),
        'B' => $ter('6200:0 6500:0.25 6850:0.5 7300:0.75 9200:1 10750:1.5 11250:2 11600:2.5 12600:3 13600:4 14950:5 16400:6 18450:7 21850:8 26000:9 27700:10 29350:11 31450:12 33950:13 37100:14 41100:15 45800:16 49500:17 53800:18 58500:19 64000:20 71000:21 80000:22 93000:23 109000:24 129000:25 163000:26 211000:27 374000:28 459000:29 555000:30 704000:31 957000:32 1405000:33 *:34'),
        'C' => $ter('6600:0 6950:0.25 7350:0.5 7800:0.75 8850:1 9800:1.25 10950:1.5 11200:1.75 12050:2 12950:3 14150:4 15550:5 17050:6 19500:7 22700:8 26600:9 28100:10 30100:11 32600:12 35400:13 38900:14 43000:15 47400:16 51200:17 55800:18 60400:19 66700:20 74500:21 83200:22 95600:23 110000:24 134000:25 169000:26 221000:27 390000:28 463000:29 561000:30 709000:31 965000:32 1419000:33 *:34'),
    ]],
    ['kind' => 'ptkp', 'effective_on' => '2016-01-01', 'source' => 'PMK 101/PMK.010/2016, https://fiskal.kemenkeu.go.id/files/peraturan/file/PMK1010102016.pdf; kategori TER dari PP 58/2023 Pasal 2', 'data' => [
        'TK/0' => [54000000, 'A'], 'TK/1' => [58500000, 'A'], 'TK/2' => [63000000, 'B'], 'TK/3' => [67500000, 'B'],
        'K/0' => [58500000, 'A'], 'K/1' => [63000000, 'B'], 'K/2' => [67500000, 'B'], 'K/3' => [72000000, 'C'],
    ]],
    ['kind' => 'pasal17', 'effective_on' => '2022-01-01', 'source' => 'UU 7/2021 Pasal 17, dibaca lewat https://pajak.go.id/id/siaran-pers/gaji-rp5-juta-kini-kena-pajak', 'data' => [
        'lapis' => [[60000000, 50000], [250000000, 150000], [500000000, 250000], [5000000000, 300000], [null, 350000]],
        'jabatan_ppm' => 50000, 'jabatan_bulan' => 500000, 'tanpa_nik_ppm' => 200000,
    ]],
    // PPh 21 ditanggung pemerintah: hanya usaha yang KLU-nya tercantum, jadi dinyalakan per orang.
    ['kind' => 'dtp', 'effective_on' => '2026-01-01', 'source' => 'PMK 105/2025, https://jdih.kemenkeu.go.id/api/download/cb203b0c-bdc8-409d-bf9c-a71264d96f60/2025pmkeuangan105.pdf', 'data' => ['batas' => 10000000, 'sampai' => '2026-12']],
    ['kind' => 'bpjs_kes', 'effective_on' => '2026-12-01', 'source' => 'Perpres 117/2026 Pasal 117, 118, 122, 123, https://perpajakan.ddtc.co.id/id/sumber-hukum/peraturan-pusat/peraturan-presiden-117-tahun-2026', 'data' => ['usaha' => 40000, 'pekerja' => 10000, 'batas' => 12000000]],
    ['kind' => 'bpjs_kes', 'effective_on' => '2020-07-01', 'source' => 'Perpres 64/2020 dan 59/2024 (dicabut Perpres 117/2026)', 'data' => ['usaha' => 40000, 'pekerja' => 10000, 'batas' => 12000000]],
    ['kind' => 'jht', 'effective_on' => '2015-07-01', 'source' => 'PP 46/2015 Pasal 16 dan 17, https://peraturan.go.id/files/pp46-2015bt.pdf', 'data' => ['usaha' => 37000, 'pekerja' => 20000, 'batas' => null]],
    ['kind' => 'jp', 'effective_on' => '2026-03-01', 'source' => 'PP 45/2015 Pasal 28 dan 29; batas upah dari surat BPJS Ketenagakerjaan B/1226/022026, https://494075.fs1.hubspotusercontent-na1.net/hubfs/494075/compliance-portal/notification-number-b1226022026.pdf', 'data' => ['usaha' => 20000, 'pekerja' => 10000, 'batas' => 11086300]],
    ['kind' => 'jp', 'effective_on' => '2025-03-01', 'source' => 'PP 45/2015 Pasal 28 dan 29; https://www.bpjsketenagakerjaan.go.id/penerima-upah.html', 'data' => ['usaha' => 20000, 'pekerja' => 10000, 'batas' => 10547400]],
    ['kind' => 'jkk', 'effective_on' => '2015-07-01', 'source' => 'PP 44/2015 Pasal 16, https://peraturan.go.id/files3/pp-no-44-tahun-2015_asli.pdf', 'data' => ['kelas' => [2400, 5400, 8900, 12700, 17400]]],
    ['kind' => 'jkm', 'effective_on' => '2015-07-01', 'source' => 'PP 44/2015 Pasal 18, https://peraturan.go.id/files3/pp-no-44-tahun-2015_asli.pdf', 'data' => ['usaha' => 3000]],
];
