<?php

namespace App\Services\Payments;

use App\Models\PaymentIntent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/** docs.midtrans.com: Core API QRIS, Snap, dan notifikasi HTTPS. */
class Midtrans extends Gateway
{
    private function api(): \Illuminate\Http\Client\PendingRequest
    {
        return Http::withBasicAuth($this->keys['server_key'], '')->acceptJson()->timeout(20);
    }

    private function base(): string
    {
        return $this->sandbox ? 'https://api.sandbox.midtrans.com' : 'https://api.midtrans.com';
    }

    public function create(PaymentIntent $i, string $label): array
    {
        $tx = ['order_id' => $i->external_id, 'gross_amount' => $i->amount];
        if ($i->kind === 'link') {
            $r = $this->check($this->api()->post(($this->sandbox ? 'https://app.sandbox.midtrans.com' : 'https://app.midtrans.com').'/snap/v1/transactions',
                ['transaction_details' => $tx, 'expiry' => ['unit' => 'hours', 'duration' => 24]]), 'Midtrans');

            return ['provider_ref' => $r['token'] ?? $i->external_id, 'url' => $r['redirect_url'] ?? null, 'expires_at' => now()->addDay()];
        }
        $r = $this->check($this->api()->post($this->base().'/v2/charge', ['payment_type' => 'qris', 'transaction_details' => $tx, 'qris' => ['acquirer' => 'gopay']]), 'Midtrans');
        if (! in_array((string) ($r['status_code'] ?? ''), ['200', '201'], true) || empty($r['qr_string'])) {
            throw new \App\Support\Fail('Midtrans tidak memberi kode QR: '.mb_substr((string) ($r['status_message'] ?? 'tanpa keterangan'), 0, 150), 502);
        }

        return ['provider_ref' => $r['transaction_id'], 'qr_string' => $r['qr_string'], 'expires_at' => now()->addMinutes(15)];
    }

    public function status(PaymentIntent $i): array
    {
        $res = $this->api()->get($this->base().'/v2/'.rawurlencode($i->external_id).'/status');
        $r = $res->json() ?? [];
        $st = $r['transaction_status'] ?? '';
        $ok = $st === 'settlement' || ($st === 'capture' && ($r['fraud_status'] ?? 'accept') === 'accept');

        return ['status' => match (true) {
            $ok && ($r['order_id'] ?? '') === $i->external_id => 'lunas',
            $st === 'expire' => 'kedaluwarsa',
            in_array($st, ['deny', 'cancel', 'failure'], true) => 'gagal',
            default => 'menunggu',
        }, 'amount' => isset($r['gross_amount']) ? (int) round((float) $r['gross_amount']) : null];
    }

    public function webhook(array $body, Request $r): ?string
    {
        $key = $this->keys['signature_key'] ?? '' ?: $this->keys['server_key'];
        $want = hash('sha512', ($body['order_id'] ?? '').($body['status_code'] ?? '').($body['gross_amount'] ?? '').$key);

        return is_string($body['signature_key'] ?? null) && hash_equals($want, $body['signature_key']) ? (string) $body['order_id'] : null;
    }
}
