<?php

namespace App\Services\Payments;

use App\Models\PaymentIntent;
use Illuminate\Http\Request;

/** Hanya untuk usaha demo. Lunas hanya lewat tombol simulasi. */
class Demo extends Gateway
{
    public function create(PaymentIntent $i, string $label): array
    {
        return ['provider_ref' => 'demo-'.$i->external_id, 'qr_string' => 'DEMO-BUKAN-PEMBAYARAN-'.$i->external_id, 'url' => null, 'expires_at' => now()->addMinutes(15)];
    }

    public function status(PaymentIntent $i): array
    {
        return ['status' => $i->status, 'amount' => $i->amount];
    }

    public function webhook(array $body, Request $r): ?string
    {
        return null;
    }
}
