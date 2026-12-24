<?php

namespace App\Http\Controllers;

use App\Models\Business;
use App\Models\Order;
use App\Models\PaymentIntent;
use App\Services\Payments\Gateway;
use App\Services\Payments\Intents;
use App\Support\Ctx;
use App\Support\Fail;
use Illuminate\Http\Request;

class PaymentController
{
    private static function view(PaymentIntent $i): array
    {
        return $i->only(['id', 'order_id', 'provider', 'kind', 'amount', 'status', 'qr_string', 'url']) + ['expires_at' => $i->expires_at?->toIso8601ZuluString()];
    }

    private static function find(string $id): PaymentIntent
    {
        return PaymentIntent::where('outlet_id', Ctx::$device->outlet_id)->find($id) ?? throw new Fail('Tagihan tidak ditemukan.', 404);
    }

    public function create(Request $r)
    {
        $d = $r->validate(['order_id' => 'required|uuid', 'amount' => 'required|integer|min:1', 'kind' => 'nullable|in:qris,link']);
        $o = Order::where('outlet_id', Ctx::$device->outlet_id)->find($d['order_id']) ?? throw new Fail('Pesanan belum tersimpan di server. Coba lagi.');

        return self::view(Intents::create($o, $d['amount'], $d['kind'] ?? 'qris'));
    }

    public function show(string $id)
    {
        return self::view(Intents::refresh(self::find($id)));
    }

    /** Hanya usaha demo: pura-pura pelanggan sudah membayar. */
    public function simulate(string $id)
    {
        $i = self::find($id);
        if (! Ctx::business()->is_demo || $i->provider !== 'demo') {
            throw new Fail('Simulasi pembayaran hanya ada di usaha demo.', 403);
        }

        return self::view(Intents::settle($i, 'lunas'));
    }

    /** Webhook hanya pemicu. Status sebenarnya selalu ditanyakan ke penyedia. */
    public function hook(Request $r, string $provider, string $business)
    {
        $b = Business::find($business);
        if (! $b || ! in_array($provider, ['midtrans', 'xendit'], true) || empty($b->secrets[$provider])) {
            return response()->json(['message' => 'tidak dikenal'], 404);
        }
        try {
            $ext = Gateway::for($b, $provider)->webhook($r->json()->all() ?: $r->all(), $r);
        } catch (Fail) {
            $ext = null;
        }
        if (! $ext) {
            return response()->json(['message' => 'tanda tangan salah'], 403);
        }
        Ctx::as($b, function () use ($ext, $provider) {
            $i = PaymentIntent::where('external_id', $ext)->where('provider', $provider)->first();
            $i && Intents::refresh($i);
        });

        return ['ok' => true];
    }
}
