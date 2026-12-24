<?php

namespace App\Services\Payments;

use App\Models\PaymentIntent;
use App\Support\Ctx;
use App\Support\Fail;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * Mesin EDC lewat Xendit Terminal (terminal-docs.xendit.co). Kasir mengirim nilai ke mesin, pelanggan menempelkan kartu,
 * dan persetujuannya hanya diambil dari Xendit, tidak pernah dari ketikan kasir.
 */
class XenditTerminal extends Gateway
{
    private function api(): \Illuminate\Http\Client\PendingRequest
    {
        return Http::baseUrl($this->sandbox ? 'https://terminal-dev.xendit.co' : 'https://terminal.xendit.co')->withBasicAuth($this->keys['secret_key'], '')->acceptJson()->timeout(20);
    }

    public function create(PaymentIntent $i, string $label): array
    {
        $t = Ctx::$device?->edc_terminal ?: throw new Fail('Perangkat ini belum dipasangkan dengan mesin EDC. Isi nomor terminalnya di Pengaturan, Perangkat.');
        $r = $this->check($this->api()->withHeaders(['idempotency-key' => $i->external_id])->post('/v1/terminal/sessions', [
            'session_type' => 'PAY', 'mode' => 'TERMINAL', 'currency' => 'IDR', 'amount' => $i->amount, 'country' => 'ID', 'reference_id' => $i->external_id, 'description' => mb_substr($label, 0, 200),
            'channel_properties' => ['terminal_id' => $t, 'order_id' => $i->external_id, 'payment_methods' => ['ID_INSERT_CARD', 'ID_CONTACTLESS', 'ID_QRIS']],
        ]), 'Xendit');

        return ['provider_ref' => $r['payment_session_id'] ?? throw new Fail('Jawaban Xendit tidak dikenali.', 502), 'expires_at' => now()->addMinutes(10)];
    }

    public function status(PaymentIntent $i): array
    {
        $s = $this->check($this->api()->get('/v1/terminal/sessions/'.rawurlencode($i->provider_ref)), 'Xendit');
        if (($s['status'] ?? '') === 'COMPLETED' && ! empty($s['latest_payment_id'])) {
            $p = $this->check($this->api()->get('/v1/terminal/payments/'.rawurlencode($s['latest_payment_id'])), 'Xendit');
            // Harus milik tagihan ini, dalam rupiah, dan tidak dibatalkan di mesin.
            if (($p['status'] ?? '') === 'SUCCEEDED' && ($p['currency'] ?? 'IDR') === 'IDR' && ($p['reference_id'] ?? $i->external_id) === $i->external_id) {
                return ['status' => 'lunas', 'amount' => (int) round($p['amount'] ?? 0)];
            }

            return ['status' => 'gagal', 'amount' => null];
        }

        return ['status' => in_array($s['status'] ?? '', ['FAILED', 'CANCELED', 'CANCELLED', 'EXPIRED'], true) ? 'gagal' : 'menunggu', 'amount' => null];
    }

    public function webhook(array $body, Request $r): ?string
    {
        $want = $this->keys['callback_token'] ?? '';
        if ($want === '' || ! hash_equals($want, (string) $r->header('x-callback-token'))) {
            return null;
        }

        return (string) ($body['data']['reference_id'] ?? $body['reference_id'] ?? '') ?: null;
    }
}
