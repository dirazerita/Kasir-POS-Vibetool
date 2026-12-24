<?php

namespace App\Services;

use App\Models\Webhook;
use App\Support\Ctx;
use Illuminate\Support\Facades\DB;

/** Pemberitahuan ke sistem lain. Dicatat dulu, dikirim oleh penjadwal, jadi kasir tidak pernah menunggu. */
class Hooks
{
    public const EVENTS = ['penjualan.selesai', 'penjualan.void', 'penjualan.refund', 'pesanan.baru', 'stok.tipis', 'shift.tutup'];

    public static function fire(string $event, array $data): void
    {
        foreach (Webhook::where('active', true)->get() as $w) {
            if (in_array($event, $w->events ?? [], true)) {
                DB::table('webhook_deliveries')->insert(['business_id' => Ctx::id(), 'webhook_id' => $w->id, 'event' => $event,
                    'payload' => json_encode(['event' => $event, 'at' => now()->toIso8601ZuluString(), 'data' => $data]),
                    'next_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }
}
