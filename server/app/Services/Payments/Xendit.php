<?php

namespace App\Services\Payments;

use App\Models\PaymentIntent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/** docs.xendit.co: QR Codes, Invoice, dan webhook dengan x-callback-token. */
class Xendit extends Gateway
{
    private function api(): \Illuminate\Http\Client\PendingRequest
    {
        return Http::withBasicAuth($this->keys['secret_key'], '')->withHeaders(['api-version' => '2022-07-31'])->acceptJson()->timeout(20);
    }

    public function create(PaymentIntent $i, string $label): array
    {
        if ($i->kind === 'link') {
            $r = $this->check($this->api()->post('https://api.xendit.co/v2/invoices', ['external_id' => $i->external_id, 'amount' => $i->amount, 'currency' => 'IDR', 'description' => $label, 'invoice_duration' => 86400]), 'Xendit');

            return ['provider_ref' => $r['id'], 'url' => $r['invoice_url'], 'expires_at' => now()->addDay()];
        }
        $r = $this->check($this->api()->post('https://api.xendit.co/qr_codes', ['reference_id' => $i->external_id, 'type' => 'DYNAMIC', 'currency' => 'IDR', 'amount' => $i->amount]), 'Xendit');

        return ['provider_ref' => $r['id'], 'qr_string' => $r['qr_string'], 'expires_at' => now()->addMinutes(30)];
    }

    public function status(PaymentIntent $i): array
    {
        if ($i->kind === 'link') {
            $r = $this->check($this->api()->get('https://api.xendit.co/v2/invoices/'.rawurlencode($i->provider_ref)), 'Xendit');
            $st = $r['status'] ?? '';

            return ['status' => in_array($st, ['PAID', 'SETTLED'], true) ? 'lunas' : ($st === 'EXPIRED' ? 'kedaluwarsa' : 'menunggu'), 'amount' => isset($r['amount']) ? (int) round($r['amount']) : null];
        }
        $r = $this->check($this->api()->get('https://api.xendit.co/qr_codes/'.rawurlencode($i->provider_ref).'/payments'), 'Xendit');
        foreach ($r['data'] ?? [] as $p) {
            if (in_array($p['status'] ?? '', ['SUCCEEDED', 'COMPLETED'], true)) {
                return ['status' => 'lunas', 'amount' => (int) round($p['amount'])];
            }
        }

        return ['status' => $i->expires_at?->isPast() ? 'kedaluwarsa' : 'menunggu', 'amount' => null];
    }

    public function webhook(array $body, Request $r): ?string
    {
        $want = $this->keys['callback_token'] ?? '';
        if ($want === '' || ! hash_equals($want, (string) $r->header('x-callback-token'))) {
            return null;
        }

        return (string) ($body['data']['reference_id'] ?? $body['external_id'] ?? '') ?: null;
    }
}
