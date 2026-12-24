<?php

return [
    'required' => 'Kolom :attribute wajib diisi.', 'string' => 'Kolom :attribute harus berupa teks.', 'integer' => 'Kolom :attribute harus bilangan bulat.', 'numeric' => 'Kolom :attribute harus angka.',
    'boolean' => 'Kolom :attribute harus ya atau tidak.', 'array' => 'Kolom :attribute tidak sah.', 'email' => 'Alamat email tidak sah.', 'url' => 'Alamat :attribute tidak sah.', 'uuid' => 'Nomor :attribute tidak sah.',
    'date' => 'Kolom :attribute bukan tanggal yang sah.', 'date_format' => 'Format :attribute tidak sah.', 'after' => ['date' => 'Kolom :attribute harus sesudah :date.'], 'in' => 'Pilihan :attribute tidak sah.', 'not_in' => 'Nilai :attribute tidak sah.',
    'regex' => 'Format :attribute tidak sah.', 'unique' => 'Kolom :attribute sudah dipakai.', 'digits' => 'Kolom :attribute harus :digits angka.', 'mimetypes' => 'Jenis berkas tidak didukung.', 'file' => 'Berkas tidak sah.', 'uploaded' => 'Berkas gagal diunggah.',
    'min' => ['numeric' => 'Kolom :attribute minimal :min.', 'string' => 'Kolom :attribute minimal :min huruf.', 'array' => 'Kolom :attribute minimal :min isi.', 'file' => 'Berkas terlalu kecil.'],
    'max' => ['numeric' => 'Kolom :attribute maksimal :max.', 'string' => 'Kolom :attribute maksimal :max huruf.', 'array' => 'Kolom :attribute maksimal :max isi.', 'file' => 'Berkas maksimal :max KB.'],
    'between' => ['numeric' => 'Kolom :attribute harus antara :min dan :max.', 'string' => 'Kolom :attribute harus :min sampai :max huruf.', 'array' => 'Isi :attribute harus :min sampai :max.', 'file' => 'Ukuran berkas tidak sesuai.'],
    'attributes' => ['business' => 'nama usaha', 'name' => 'nama', 'email' => 'email', 'password' => 'kata sandi', 'pin' => 'PIN', 'phone' => 'nomor HP', 'items' => 'barang', 'amount' => 'jumlah', 'date' => 'tanggal', 'starts_at' => 'waktu', 'note' => 'catatan', 'score' => 'nilai'],
];
