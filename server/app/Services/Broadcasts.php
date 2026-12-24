<?php

namespace App\Services;

use App\Models\Broadcast;
use App\Models\BroadcastItem;
use App\Models\Customer;
use App\Support\Audit;
use App\Support\Ctx;
use App\Support\Fail;
use App\Support\Settings;
use Illuminate\Support\Facades\DB;

/** Pesan promosi massal: hanya ke pelanggan yang mengizinkan, dan selalu ada cara berhenti. */
class Broadcasts
{
    public static function provider(): ?string
    {
        $p = Settings::for()['wa_provider'];

        return $p === 'demo' && ! Ctx::business()->is_demo ? null : $p;
    }

    public static function templates(): array
    {
        return match (self::provider()) {
            'demo' => [['name' => 'promo_contoh', 'language' => 'id', 'body' => "Halo {{1}}, ada promo di {{2}} minggu ini.\nTidak ingin menerima lagi? {{3}}", 'footer' => '', 'buttons' => ['Berhenti'], 'media' => false]],
            'meta' => Meta::templates(),
            default => throw new Fail('Sambungkan WhatsApp dulu di Pengaturan, Pesan.'),
        };
    }

    public static function audience(array $a)
    {
        $tz = Settings::for()['timezone'];
        $q = Customer::where('consent_marketing', true)->whereNotNull('phone');
        if (! empty($a['tier_id'])) {
            $q->where('tier_id', $a['tier_id']);
        }
        if (! empty($a['idle_days'])) {
            $q->where('last_visit_at', '<', now()->subDays((int) $a['idle_days']));
        }
        if (! empty($a['recent_days'])) {
            $q->where('last_visit_at', '>=', now()->subDays((int) $a['recent_days']));
        }
        if (! empty($a['birthday'])) {
            $q->whereMonth('birthday', now()->setTimezone($tz)->month);
        }

        return $q;
    }

    private const STOPWORD = '/\b(berhenti|stop|unsubscribe|henti)\b/i';

    /** Template yang dipakai harus memberi pelanggan jalan keluar. */
    public static function hasStop(array $t, array $params): bool
    {
        return in_array('link_berhenti', $params, true) || preg_match(self::STOPWORD, $t['body'].' '.$t['footer'].' '.implode(' ', $t['buttons']));
    }

    public static function create(array $d): Broadcast
    {
        $t = collect(self::templates())->first(fn ($x) => $x['name'] === $d['template'] && $x['language'] === $d['language']) ?? throw new Fail('Template itu belum disetujui Meta atau bukan template promosi.');
        $t['media'] && throw new Fail('Template dengan gambar atau video belum didukung. Pakai template berisi teks.');
        $n = preg_match_all('/\{\{\d+\}\}/', $t['body'], $m) ? count(array_unique($m[0])) : 0;
        $params = array_values($d['params'] ?? []);
        count($params) === $n || throw new Fail("Template ini perlu $n isian.");
        foreach ($params as $p) {
            in_array($p, ['nama', 'usaha', 'link_toko', 'link_berhenti'], true) || (is_string($p) && str_starts_with($p, 'teks:') && strlen($p) > 5 && strlen($p) <= 300) || throw new Fail('Isian template belum lengkap.');
        }
        self::hasStop($t, $params) || throw new Fail('Template ini tidak memberi cara berhenti. Tambahkan tombol Berhenti di template, atau isi salah satu bagiannya dengan tautan berhenti.');

        return DB::transaction(function () use ($d, $t, $params) {
            $b = Broadcast::create(['name' => $d['name'], 'template' => $t['name'], 'language' => $t['language'], 'body' => $t['body'], 'params' => $params, 'audience' => $d['audience'] ?? [], 'user_id' => Ctx::$user?->id, 'start_at' => $d['start_at'] ?? now()]);
            $seen = [];
            foreach (self::audience($d['audience'] ?? [])->cursor() as $c) {
                if (isset($seen[$c->phone])) {
                    continue;
                }
                $seen[$c->phone] = 1;
                BroadcastItem::create(['broadcast_id' => $b->id, 'customer_id' => $c->id, 'phone' => $c->phone, 'next_at' => $b->start_at]);
            }
            $seen || throw new Fail('Tidak ada pelanggan yang mengizinkan promosi di pilihan ini.');
            Audit::log('promosi', "Promosi {$b->name} dijadwalkan ke ".count($seen).' pelanggan', ['subject_type' => 'broadcast', 'subject_id' => $b->id, 'warn' => true]);

            return $b;
        });
    }

    public static function stopToken(Customer $c): string
    {
        return $c->id.'.'.substr(hash_hmac('sha256', "berhenti|{$c->business_id}|{$c->id}", (string) config('app.key')), 0, 24);
    }

    public static function text(Broadcast $b, Customer $c): array
    {
        $biz = Ctx::business();

        return array_map(fn ($p) => match (true) {
            $p === 'nama' => $c->name ?: 'Pelanggan',
            $p === 'usaha' => $biz->name,
            $p === 'link_toko' => url("/toko/{$biz->slug}"),
            $p === 'link_berhenti' => url('/berhenti/'.self::stopToken($c)),
            default => substr($p, 5),
        }, $b->params ?? []);
    }

    public static function optOut(Customer $c, string $from): void
    {
        if ($c->consent_marketing) {
            $c->update(['consent_marketing' => false, 'consent_from' => mb_substr($from, 0, 60)]);
            Audit::log('promosi', "{$c->name} berhenti menerima promosi ($from)", ['subject_type' => 'customer', 'subject_id' => $c->id]);
        }
        BroadcastItem::where('customer_id', $c->id)->where('status', 'antre')->update(['status' => 'lewati', 'error' => 'Pelanggan meminta berhenti']);
    }

    /** Kirim giliran berikutnya untuk satu usaha. Dipanggil penjadwal tiap menit. */
    public static function tick(int $max = 40): int
    {
        $s = Settings::for();
        $prov = self::provider();
        $hour = now()->setTimezone($s['timezone'])->hour;
        if (! $prov || ($prov !== 'demo' && ($hour < $s['promo_from'] || $hour >= $s['promo_to']))) {
            return 0;
        }
        // Yang tertinggal di tengah kiriman (server mati) tidak diulang, karena bisa jadi sudah sampai.
        BroadcastItem::where('status', 'kirim')->where('updated_at', '<', now()->subMinutes(10))->update(['status' => 'gagal', 'error' => 'Terputus saat mengirim, tidak diulang']);
        $live = Broadcast::where('status', 'jalan')->where('start_at', '<=', now())->orderBy('start_at')->get()->keyBy('id');
        $sent = 0;
        foreach (BroadcastItem::whereIn('broadcast_id', $live->keys())->where('status', 'antre')->where('next_at', '<=', now())->orderBy('next_at')->limit($max)->get() as $it) {
            $b = $live[$it->broadcast_id];
            if ($b->status !== 'jalan' || Broadcast::whereKey($b->id)->value('status') !== 'jalan') {
                continue;
            }
            $c = Customer::find($it->customer_id);
            // Izin dan nomor diperiksa lagi tepat sebelum mengirim.
            if (! $c || ! $c->consent_marketing || $c->phone !== $it->phone) {
                $it->update(['status' => 'lewati', 'error' => 'Tidak lagi mengizinkan promosi']);

                continue;
            }
            if (BroadcastItem::where('customer_id', $c->id)->where('id', '!=', $it->id)->whereIn('status', ['kirim', 'terkirim', 'sampai', 'dibaca'])->where('updated_at', '>', now()->subHours(20))->exists()) {
                $it->update(['next_at' => now()->addHours(6)]); // paling banyak satu promosi sehari

                continue;
            }
            if (! BroadcastItem::whereKey($it->id)->where('status', 'antre')->update(['status' => 'kirim', 'attempts' => $it->attempts + 1, 'updated_at' => now()])) {
                continue;
            }
            $it->refresh();
            try {
                $r = $prov === 'demo' ? ['id' => 'simulasi-'.$it->id, 'code' => 0, 'error' => null] : Meta::marketing($it->phone, $b->template, $b->language, self::text($b, $c));
            } catch (Fail $e) {
                $it->update(['status' => 'antre', 'next_at' => now()->addHour()]);
                self::pause($b, $e->getMessage());

                continue;
            } catch (\Illuminate\Http\Client\ConnectionException) {
                $it->update(['status' => 'gagal', 'error' => 'WhatsApp tidak menjawab, tidak diulang']);

                continue;
            }
            $sent++;
            if (! $r['code']) {
                $it->update(['status' => 'terkirim', 'message_id' => $r['id']]);
            } else {
                self::fail($b, $it, $c, $r['code'], (string) $r['error']);
            }
        }
        foreach ($live as $b) {
            if ($b->status === 'jalan' && ! BroadcastItem::where('broadcast_id', $b->id)->whereIn('status', ['antre', 'kirim'])->exists()) {
                $b->update(['status' => 'selesai']);
            }
        }

        return $sent;
    }

    private static function pause(Broadcast $b, string $why): void
    {
        $b->update(['status' => 'jeda', 'note' => mb_substr($why, 0, 290)]);
        Audit::log('promosi', "Promosi {$b->name} dijeda: $why", ['subject_type' => 'broadcast', 'subject_id' => $b->id, 'warn' => true]);
    }

    public static function fail(Broadcast $b, BroadcastItem $it, ?Customer $c, int $code, string $why): void
    {
        if (in_array($code, Meta::LATER, true) && $it->attempts < 4) {
            $it->update(['status' => 'antre', 'next_at' => now()->addMinutes(5 * 2 ** $it->attempts), 'error' => $why]);
        } elseif (in_array($code, Meta::STOP, true)) {
            $it->update(['status' => 'antre', 'next_at' => now()->addHour(), 'error' => $why]);
            self::pause($b, "WhatsApp menolak ($code): $why");
        } else {
            $it->update(['status' => 'gagal', 'error' => mb_substr("$code: $why", 0, 290)]);
            $code === 131050 && $c && self::optOut($c, 'WhatsApp');
        }
    }

    /** Kabar sampai, dibaca, atau gagal dari webhook. Urutannya bisa terbalik, jadi hanya boleh maju. */
    public static function status(string $messageId, string $status, array $errors): void
    {
        $it = BroadcastItem::where('message_id', $messageId)->first();
        if (! $it) {
            return;
        }
        $rank = ['terkirim' => 1, 'sampai' => 2, 'dibaca' => 3];
        $new = ['sent' => 'terkirim', 'delivered' => 'sampai', 'read' => 'dibaca'][$status] ?? null;
        if ($new && $rank[$new] > ($rank[$it->status] ?? 9)) {
            $it->update(['status' => $new]);
        } elseif ($status === 'failed' && $it->status === 'terkirim') {
            $it->attempts = 9; // penyedia sudah menerimanya, jadi tidak dikirim ulang
            self::fail(Broadcast::find($it->broadcast_id), $it, Customer::find($it->customer_id), (int) ($errors[0]['code'] ?? 0), (string) ($errors[0]['title'] ?? $errors[0]['message'] ?? 'gagal'));
        }
    }

    public static function view(Broadcast $b): array
    {
        $n = BroadcastItem::where('broadcast_id', $b->id)->selectRaw('status, count(*) n')->groupBy('status')->pluck('n', 'status');

        return $b->toArray() + ['counts' => $n, 'total' => $n->sum()];
    }
}
