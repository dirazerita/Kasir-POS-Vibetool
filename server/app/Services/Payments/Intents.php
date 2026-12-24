<?php

namespace App\Services\Payments;

use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentIntent;
use App\Models\User;
use App\Services\SaleService;
use App\Support\Audit;
use App\Support\Ctx;
use App\Support\Fail;
use App\Support\Settings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Intents
{
    /** Tagihan untuk pesanan yang sudah tersimpan di server. Memanggil penyedia di luar transaksi database. */
    public static function create(Order $o, int $amount, string $kind = 'qris'): PaymentIntent
    {
        $b = Ctx::business();
        $provider = Settings::for()[$kind === 'edc' ? 'edc_provider' : 'payment_provider'] ?? ($kind === 'edc' ? throw new Fail('Mesin EDC belum disambungkan. Buka Pengaturan, Pembayaran.') : null);
        $gw = Gateway::for($b, $provider);
        $have = (int) $o->payments()->where('reversed', false)->sum('amount');
        if ($o->status !== 'buka' || $amount <= 0 || $amount > $o->total - $have) {
            throw new Fail('Nilai tagihan tidak sesuai dengan pesanan.');
        }
        $old = PaymentIntent::where('order_id', $o->id)->where('kind', $kind)->where('amount', $amount)->where('status', 'menunggu')->where('expires_at', '>', now()->addMinute())->first();
        if ($old) {
            return $old;
        }
        $i = PaymentIntent::create(['outlet_id' => $o->outlet_id, 'order_id' => $o->id, 'provider' => $provider, 'sandbox' => Gateway::sandbox($b, $provider), 'kind' => $kind, 'amount' => $amount, 'status' => 'menunggu', 'external_id' => 'KV-'.strtoupper(Str::random(16))]);
        try {
            $r = $gw->create($i, $b->name.' '.$o->no);
        } catch (\Throwable $e) {
            $i->update(['status' => 'gagal']);
            throw $e instanceof Fail ? $e : new Fail('Penyedia pembayaran tidak bisa dihubungi. Coba lagi atau pakai cara bayar lain.', 502);
        }
        $i->update($r);

        return $i;
    }

    /** Tanyakan status ke penyedia. Hanya jawaban penyedia dengan nilai yang pas yang bisa membuat tagihan lunas. */
    public static function refresh(PaymentIntent $i): PaymentIntent
    {
        if ($i->status === 'lunas' || $i->provider === 'demo') {
            return $i;
        }
        try {
            $r = Gateway::for(Ctx::business(), $i->provider)->status($i);
        } catch (Fail $e) {
            throw $e;
        } catch (\Throwable) {
            throw new Fail('Penyedia pembayaran tidak bisa dihubungi. Coba cek lagi sebentar.', 502);
        }
        if ($r['status'] === 'lunas' && $r['amount'] !== $i->amount) {
            Audit::log('bayar_beda', "Tagihan {$i->external_id} dibayar ".Audit::rp((int) $r['amount']).', seharusnya '.Audit::rp($i->amount), ['outlet_id' => $i->outlet_id, 'warn' => true]);

            return $i;
        }

        return $r['status'] === $i->status ? $i : self::settle($i, $r['status']);
    }

    public static function settle(PaymentIntent $i, string $status): PaymentIntent
    {
        return DB::transaction(function () use ($i, $status) {
            Ctx::clearRev();
            $i = PaymentIntent::lockForUpdate()->find($i->id);
            if ($i->status === 'lunas') {
                return $i;
            }
            if ($i->provider === 'demo' && ! Ctx::business()->is_demo) {
                throw new Fail('Pembayaran demo tidak berlaku untuk usaha sungguhan.');
            }
            $i->update(['status' => $status, 'paid_at' => $status === 'lunas' ? now() : null]);
            $o = Order::lockForUpdate()->find($i->order_id);
            // Pesanan dari pelanggan (toko online, QR meja): tidak ada kasir yang menunggu, jadi langsung dicatat.
            if ($status === 'lunas' && $o && self::real($i) && ! empty($o->meta['publik']) && ! Payment::where('intent_id', $i->id)->exists()) {
                // Uangnya sudah masuk, jadi status lunas selalu disimpan walau tagihannya sudah berubah atau ditutup.
                if ($o->status !== 'buka' || $i->amount > $o->total - (int) $o->payments()->where('reversed', false)->sum('amount')) {
                    self::orphan($i, $o);

                    return $i;
                }
                $owner = User::with('role')->where('active', true)->get()->first(fn ($u) => $u->can_do('pengaturan'));
                SaleService::deposit(['order_id' => $o->id, 'payment' => ['id' => (string) Str::uuid7(), 'method' => $i->kind === 'link' ? 'link' : 'qris_dinamis', 'amount' => $i->amount, 'intent_id' => $i->id]], $owner);
            }

            return $i;
        });
    }

    /** Pembayaran mode uji atau tiruan hanya boleh menyelesaikan penjualan di usaha contoh. */
    public static function real(PaymentIntent $i): bool
    {
        return Ctx::business()->is_demo || (! $i->sandbox && $i->provider !== 'demo');
    }

    /** Uang masuk yang tidak terpasang ke penjualan mana pun: beri tahu pemilik sekali supaya dikembalikan. */
    public static function orphan(PaymentIntent $i, ?Order $o): void
    {
        if (! self::real($i)) {
            return;
        }
        if (DB::table('audit_logs')->where('business_id', Ctx::id())->where('action', 'bayar_lebih')->where('subject_id', $i->id)->exists()) {
            return;
        }
        Audit::log('bayar_lebih', 'Pembayaran online '.Audit::rp($i->amount).' untuk '.($o?->no ?? 'pesanan yang sudah dihapus').' masuk, tetapi tidak terpakai karena tagihannya sudah berubah atau ditutup. Kembalikan ke pelanggan lewat dasbor '.ucfirst($i->provider).", kode {$i->external_id}",
            ['outlet_id' => $i->outlet_id, 'subject_type' => 'payment_intent', 'subject_id' => $i->id, 'warn' => true]);
    }
}
