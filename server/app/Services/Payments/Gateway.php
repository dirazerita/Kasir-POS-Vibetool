<?php

namespace App\Services\Payments;

use App\Models\Business;
use App\Models\PaymentIntent;
use App\Support\Fail;

abstract class Gateway
{
    public function __construct(protected array $keys, protected bool $sandbox) {}

    /** Buat tagihan. @return array{provider_ref:string,qr_string?:string,url?:string,expires_at?:string} */
    abstract public function create(PaymentIntent $i, string $label): array;

    /** Tanya status langsung ke penyedia. @return array{status:string,amount:?int} status: menunggu|lunas|gagal|kedaluwarsa */
    abstract public function status(PaymentIntent $i): array;

    /** Periksa keaslian webhook dan ambil nomor tagihannya. null bila tidak sah. */
    abstract public function webhook(array $body, \Illuminate\Http\Request $r): ?string;

    public static function for(Business $b, ?string $provider = null): self
    {
        $s = array_merge(\App\Support\Settings::DEFAULTS, $b->settings ?? []);
        $provider ??= $s['payment_provider'];
        $k = $b->secrets[$provider] ?? [];
        $box = self::sandbox($b, $provider);

        return match ($provider) {
            'midtrans' => empty($k['server_key']) ? throw new Fail('Isi Server Key Midtrans dulu di Pengaturan.') : new Midtrans($k, $box),
            'xendit' => empty($k['secret_key']) ? throw new Fail('Isi Secret Key Xendit dulu di Pengaturan.') : new Xendit($k, $box),
            'xendit_edc' => empty($k['secret_key']) ? throw new Fail('Isi kunci In-Person Payment Xendit dulu di Pengaturan.') : new XenditTerminal($k, $box),
            'demo' => $b->is_demo ? new Demo([], true) : throw new Fail('Pembayaran demo hanya ada di usaha demo.'),
            default => throw new Fail('Pembayaran online belum diaktifkan. Buka Pengaturan, Pembayaran.'),
        };
    }

    public static function sandbox(Business $b, ?string $provider): bool
    {
        return $provider === 'demo' || (bool) ($b->settings[$provider === 'xendit_edc' ? 'edc_sandbox' : 'payment_sandbox'] ?? false);
    }

    protected function check(\Illuminate\Http\Client\Response $r, string $who): array
    {
        if ($r->failed()) {
            \Illuminate\Support\Facades\Log::warning("$who menolak: ".$r->status().' '.mb_substr($r->body(), 0, 500));
            throw new Fail("$who menolak permintaan (kode {$r->status()}). Periksa kunci dan status akun Anda.", 502);
        }

        return $r->json() ?? [];
    }
}
