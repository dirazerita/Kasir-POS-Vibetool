<?php

namespace App\Support;

use App\Models\Business;
use App\Models\Outlet;

class Settings
{
    public const DEFAULTS = [
        'timezone' => 'Asia/Jakarta',
        'day_start_hour' => 0,         // jam mulai hari usaha (kafe malam bisa 4)
        'tax_type' => 'none',          // none, ppn, pbjt
        'tax_name' => 'Pajak',
        'tax_bp' => 0,
        'tax_inclusive' => false,
        'service_bp' => 0,
        'service_base' => 'after',     // after | before (diskon)
        'service_channels' => ['dinein'],
        'round_to' => 100,             // pembulatan tunai; 0 = tidak
        'round_mode' => 'nearest',     // nearest, down, up
        'allow_negative' => true,      // boleh jual walau stok habis
        'discount_limit_bp' => 1000,   // di atas ini perlu persetujuan
        'void_needs_approval' => true,
        'refund_needs_approval' => true,
        'refund_days' => 14,
        'blind_close' => false,        // sembunyikan kas seharusnya saat tutup shift
        'require_shift' => true,
        'require_opname_close' => false,
        'auto_lock_min' => 10,
        'points_per_rp' => 10000,      // belanja berapa rupiah dapat 1 poin; 0 = mati
        'point_value' => 100,          // nilai tukar 1 poin
        'qris_fee_bp' => 70,
        'qris_free_until' => 100000,
        'edc_fee_bp' => 0,
        'static_qris' => null,         // isi teks QRIS statis milik toko
        'bank_info' => null,
        'receipt_header' => null,
        'receipt_footer' => 'Terima kasih',
        'receipt_width' => 32,
        'receipt_logo' => null,
        'receipt_show_tax' => true,
        'payment_provider' => null,    // midtrans, xendit, demo
        'payment_sandbox' => false,
        'edc_provider' => null,        // xendit_edc, demo
        'edc_sandbox' => false,
        'ppob_provider' => null,       // digiflazz, demo
        'ppob_sandbox' => false,
        'courier_provider' => null,    // biteship, demo
        'courier_list' => 'jne,sicepat,jnt,anteraja',
        'courier_postal' => null,      // kode pos asal
        'courier_phone' => null,       // telepon untuk kurir yang menjemput
        'courier_default_g' => 500,    // berat bila barang belum diisi beratnya
        'wa_provider' => null,         // meta, demo
        'wa_price' => 587,             // perkiraan biaya satu pesan promosi
        'promo_from' => 9,             // jam kirim promosi
        'promo_to' => 20,
        'chat_bot' => true,
        'chat_ai' => false,
        'chat_hours' => null,
        'chat_info' => null,
        'ai_provider' => null,         // anthropic, demo
        'ai_model' => 'claude-opus-5-6',
        'ai_daily' => 50,
        'store_open' => false,
        'store_note' => null,
        'store_delivery_fee' => 0,
        'table_order_open' => false,
        'booking_open' => false,
        'report_email' => null,
        'attendance_radius_m' => 200,
        'attendance_photo' => false,
        'payroll_tax' => false,        // hitung PPh 21 di slip gaji
        'payroll_jkk_class' => 1,      // kelas risiko JKK 1-5 dari BPJS Ketenagakerjaan
        'payroll_umk' => 0,            // batas bawah upah BPJS Kesehatan; 0 = usaha mikro atau kecil
        'cost_method' => 'rata',       // rata, fifo; hanya diganti lewat CostMethod
        'cost_method_since' => null,
        'currencies' => [],            // [{code,rate}]
    ];

    public static function for(?Outlet $o = null, ?Business $b = null): array
    {
        $b ??= Ctx::business();

        return array_merge(self::DEFAULTS, $b->settings ?? [], $o?->settings ?? []);
    }

    public static function clean(array $in): array
    {
        $out = array_diff_key(array_intersect_key($in, self::DEFAULTS), ['cost_method' => 1, 'cost_method_since' => 1]);
        foreach ($out as $k => $v) {
            $d = self::DEFAULTS[$k];
            if (is_int($d)) {
                $out[$k] = max(0, (int) $v);
            } elseif (is_bool($d)) {
                $out[$k] = (bool) $v;
            } elseif (is_array($d)) {
                $out[$k] = is_array($v) ? array_values($v) : [];
            } else {
                $out[$k] = $v === null || $v === '' ? null : mb_substr((string) $v, 0, 2000);
            }
        }
        foreach (['tax_bp' => 5000, 'service_bp' => 5000, 'qris_fee_bp' => 1000, 'edc_fee_bp' => 1000, 'day_start_hour' => 23, 'payroll_jkk_class' => 5, 'promo_from' => 21, 'promo_to' => 21, 'ai_daily' => 1000] as $k => $max) {
            if (isset($out[$k])) {
                $out[$k] = min($max, $out[$k]);
            }
        }
        if (isset($out['timezone']) && ! in_array($out['timezone'], timezone_identifiers_list(), true)) {
            unset($out['timezone']);
        }

        return $out;
    }

    /** Tanggal usaha dan jam lokal untuk suatu waktu. */
    public static function local(\DateTimeInterface $utc, array $s): array
    {
        $l = \Carbon\CarbonImmutable::instance($utc)->setTimezone($s['timezone']);

        return [$l->subHours($s['day_start_hour'])->toDateString(), $l->hour];
    }

    public static function today(?Outlet $o = null): string
    {
        return self::local(now(), self::for($o))[0];
    }
}
