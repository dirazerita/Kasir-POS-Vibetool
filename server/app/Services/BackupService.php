<?php

namespace App\Services;

use App\Models\Outlet;
use App\Support\Audit;
use App\Support\Ctx;
use App\Support\Fail;
use App\Support\Settings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Cadangan satu usaha dan pemulihannya. Pemulihan hanya pernah menghapus dan menulis baris milik usaha yang sedang masuk.
 * Berkas dari usaha lain (misalnya pindah server) ditulis dengan nomor baru, jadi tidak mungkin menimpa data pemilik nomor aslinya.
 */
class BackupService
{
    /** Diganti seluruhnya oleh isi cadangan. Urutan ini juga urutan menulis. */
    public const TABLES = ['outlets', 'roles', 'users', 'pay_profiles', 'rate_tables', 'categories', 'stations', 'price_levels', 'modifier_groups', 'products', 'stocks', 'stock_layers', 'stock_movements', 'stock_batches', 'serials',
        'suppliers', 'purchases', 'stock_docs', 'customer_tiers', 'customers', 'customer_ledger', 'customer_packages', 'promos', 'vouchers', 'gift_cards', 'feedbacks', 'dining_tables', 'bookings', 'shifts', 'cash_moves',
        'orders', 'order_items', 'payments', 'refunds', 'attendances', 'work_schedules', 'payrolls', 'sales_targets', 'accounts', 'journals', 'journal_lines', 'expenses', 'bank_lines'];

    /** Tidak pernah dihapus: catatan uang dan pesan yang juga ada di pihak lain, serta jejak audit. Yang belum ada saja yang ditambahkan. */
    public const KEEP = ['payment_intents', 'ppob_tx', 'shipments', 'broadcasts', 'broadcast_items', 'chats', 'chat_messages', 'audit_logs'];

    /** Kolom penunjuk yang tidak boleh mengarah ke usaha lain. */
    private const LINKS = ['outlet_id' => 'outlets', 'product_id' => 'products', 'customer_id' => 'customers', 'order_id' => 'orders', 'user_id' => 'users', 'role_id' => 'roles', 'account_id' => 'accounts', 'journal_id' => 'journals',
        'category_id' => 'categories', 'supplier_id' => 'suppliers', 'shift_id' => 'shifts', 'table_id' => 'dining_tables', 'station_id' => 'stations', 'parent_id' => 'products', 'tier_id' => 'customer_tiers', 'intent_id' => 'payment_intents'];

    private const UUID = '/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/';

    private static function rows(string $t)
    {
        return $t === 'journal_lines'
            ? DB::table($t)->whereIn('journal_id', DB::table('journals')->where('business_id', Ctx::id())->select('id'))
            : DB::table($t)->where('business_id', Ctx::id());
    }

    /** Tulis cadangan sepotong-sepotong, satu baris data per baris teks, supaya usaha besar pun tidak menghabiskan memori. */
    public static function write(callable $put): void
    {
        $b = Ctx::business();
        $js = fn ($v) => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        $put(substr($js(['aplikasi' => 'Kasir Vibetool', 'versi' => 2, 'usaha_id' => $b->id, 'usaha' => $b->name, 'jenis' => $b->type, 'dibuat' => now()->toIso8601ZuluString(), 'pengaturan' => $b->settings ?? new \stdClass]), 0, -1)."\n");
        $n = [];
        $list = function (string $t, iterable $rows) use ($put, $js, &$n) {
            $put(','.$js($t).":[\n");
            $n[$t] = 0;
            foreach ($rows as $row) {
                $put(($n[$t]++ ? ',' : '').$js($row)."\n");
            }
            $put("]\n");
        };
        $photos = [];
        foreach ([...self::TABLES, ...self::KEEP] as $t) {
            $list($t, (function () use ($t, &$photos) {
                foreach (self::rows($t)->orderBy('id')->lazy(500) as $row) {
                    unset($row->password, $row->pin_key, $row->pin_salt, $row->pin_check);
                    if ($t === 'products' && $row->image) {
                        $photos[$row->image] = 1;
                    }
                    yield $row;
                }
            })());
        }
        $list('counters', DB::table('counters')->where('business_id', $b->id)->get());
        $list('gambar', (function () use ($photos) {
            foreach (array_keys($photos) as $url) {
                $p = ltrim($url, '/');
                if (Storage::disk('local')->exists($p)) {
                    yield ['url' => $url, 'data' => base64_encode(Storage::disk('local')->get($p))];
                }
            }
        })());
        $put(',"jumlah":'.$js($n)."\n}\n");
    }

    // ------------------------------------------------------------------ baca

    /** @return array kepala berkas */
    private static function head(string $path): array
    {
        $f = @fopen($path, 'r') ?: throw new Fail('Berkas cadangan tidak bisa dibaca.');
        $line = (string) fgets($f, 8_000_000);
        fclose($f);
        $h = json_decode(rtrim($line).'}', true);
        if (! is_array($h)) {
            // Cadangan versi pertama ditulis dalam satu baris.
            filesize($path) <= 64_000_000 || throw new Fail('Berkas ini bukan cadangan Kasir Vibetool.');
            $h = json_decode((string) file_get_contents($path), true);
            $h = is_array($h) ? ['versi' => 1, 'usaha_id' => $h['outlets'][0]['business_id'] ?? null, 'isi' => $h] + $h : [];
        }
        ($h['aplikasi'] ?? '') === 'Kasir Vibetool' && Str::isUuid($h['usaha_id'] ?? '') || throw new Fail('Berkas ini bukan cadangan Kasir Vibetool.');
        ($h['versi'] ?? 1) <= 2 || throw new Fail('Cadangan ini dibuat aplikasi yang lebih baru. Perbarui server dulu.');

        return $h;
    }

    /** @return \Generator<string,array> nama tabel => baris */
    private static function read(string $path, array $h): \Generator
    {
        if (isset($h['isi'])) {
            foreach ([...self::TABLES, ...self::KEEP] as $t) {
                foreach ($h['isi'][$t] ?? [] as $row) {
                    yield $t => $row;
                }
            }

            return;
        }
        $f = fopen($path, 'r');
        fgets($f);
        $t = null;
        $n = [];
        $done = false;
        try {
            while (($line = fgets($f)) !== false) {
                $line = trim($line);
                if ($t === null) {
                    if (preg_match('/^,"([a-z_]+)":\[$/', $line, $m)) {
                        $t = $m[1];
                        $n[$t] = 0;
                    } elseif (str_starts_with($line, ',"jumlah":')) {
                        // Berkas yang terpotong saat diunduh ketahuan di sini.
                        $done = json_decode(substr($line, 10), true) == $n;
                    }
                } elseif ($line === ']') {
                    $t = null;
                } else {
                    $row = json_decode(ltrim($line, ','), true);
                    is_array($row) || throw new Fail('Berkas cadangan rusak.');
                    $n[$t]++;
                    yield $t => $row;
                }
            }
        } finally {
            fclose($f);
        }
        $done || throw new Fail('Berkas cadangan tidak lengkap. Unduh ulang lalu coba lagi.');
    }

    /** Ringkasan isi berkas sebelum pemilik memutuskan. */
    public static function check(string $path): array
    {
        $h = self::head($path);
        $n = [];
        $last = null;
        foreach (self::read($path, $h) as $t => $row) {
            $n[$t] = ($n[$t] ?? 0) + 1;
            if ($t === 'orders' && ($row['business_date'] ?? '') > $last) {
                $last = $row['business_date'];
            }
        }
        $show = ['outlets' => 'Outlet', 'products' => 'Produk', 'customers' => 'Pelanggan', 'orders' => 'Penjualan', 'purchases' => 'Pembelian', 'users' => 'Karyawan', 'journals' => 'Jurnal'];

        return ['name' => $h['usaha'] ?? '', 'made_at' => $h['dibuat'] ?? null, 'same' => $h['usaha_id'] === Ctx::id(), 'last_sale' => $last, 'version' => $h['versi'] ?? 1,
            'rows' => array_map(fn ($t, $l) => ['label' => $l, 'file' => $n[$t] ?? 0, 'now' => self::rows($t)->count()], array_keys($show), $show)];
    }

    // ------------------------------------------------------------------ pulihkan

    /** Simpan keadaan sekarang di server supaya pemulihan yang keliru bisa dibatalkan. */
    public static function snapshot(): string
    {
        $dir = 'cadangan/'.Ctx::id();
        $disk = Storage::disk('local');
        $disk->makeDirectory($dir);
        $name = now()->format('Ymd-His').'-'.Str::lower(Str::random(6)).'.json';
        $f = fopen($disk->path("$dir/$name"), 'w') ?: throw new Fail('Server tidak bisa menyimpan cadangan pengaman.');
        try {
            self::write(function (string $s) use ($f) {
                fwrite($f, $s) === strlen($s) || throw new Fail('Ruang server habis. Pemulihan dibatalkan.');
            });
        } finally {
            fclose($f);
        }
        foreach (array_slice(array_reverse(self::snapshots()), 5) as $old) {
            $disk->delete("$dir/{$old['name']}");
        }

        return $name;
    }

    /** @return array<int,array{name:string,at:string,size:int}> terlama dulu */
    public static function snapshots(): array
    {
        $disk = Storage::disk('local');
        $files = $disk->files('cadangan/'.Ctx::id());
        sort($files);

        return array_map(fn ($p) => ['name' => basename($p), 'at' => \Carbon\CarbonImmutable::createFromTimestampUTC($disk->lastModified($p))->toIso8601ZuluString(), 'size' => $disk->size($p)], $files);
    }

    public static function snapshotPath(string $name): string
    {
        $p = 'cadangan/'.Ctx::id().'/'.$name;
        preg_match('/^[0-9a-z\-]+\.json$/', $name) && Storage::disk('local')->exists($p) || throw new Fail('Cadangan pengaman itu tidak ada.');

        return Storage::disk('local')->path($p);
    }

    /** Nomor pengganti yang tetap sama untuk usaha dan nomor asal yang sama; urutan waktunya dipertahankan. */
    private static function newId(string $old): string
    {
        $h = hash('sha256', Ctx::id()."|$old");

        return substr($old, 0, 13).'-7'.substr($h, 0, 3).'-a'.substr($h, 3, 3).'-'.substr($h, 6, 12);
    }

    /** Harus dipanggil di dalam transaksi. */
    public static function restore(string $path): array
    {
        DB::transactionLevel() > 0 || throw new \LogicException('Pemulihan harus dalam transaksi.');
        $own = Ctx::id();
        $me = Ctx::$user;
        $h = self::head($path);
        $foreign = $h['usaha_id'] !== $own;
        // Baris usaha dikunci sampai selesai; kasir yang sedang mengirim menunggu.
        $b = \App\Models\Business::lockForUpdate()->find($own);
        $fix = [$h['usaha_id'] => $own];
        $keepUsers = DB::table('users')->where('business_id', $own)->get()->keyBy('id');
        if ($foreign && $me->email) {
            foreach (self::read($path, $h) as $t => $row) {
                if ($t === 'users' && strcasecmp((string) ($row['email'] ?? ''), $me->email) === 0) {
                    $fix[$row['id']] = $me->id;
                }
                if ($t === 'products') {
                    break;
                }
            }
        }
        $map = fn (string $json) => $foreign ? preg_replace_callback(self::UUID, fn ($m) => $fix[$m[0]] ?? self::newId($m[0]), $json) : $json;

        // Pelanggan yang sudah minta berhenti menerima promosi tetap berhenti, walau cadangannya lebih lama dari permintaannya.
        $stop = [];
        foreach (DB::table('customers')->where('business_id', $own)->where('consent_marketing', false)->whereNotNull('consent_from')->get(['id', 'phone', 'consent_from']) as $c) {
            $stop[$c->id] = $stop[$c->phone ?? $c->id] = $c->consent_from;
        }
        foreach (array_reverse(self::TABLES) as $t) {
            self::rows($t)->delete();
        }
        Ctx::clearRev();
        $rev = Ctx::nextRev($own);
        $now = now();
        $cols = $buf = $have = $count = [];
        $role = null;
        $flush = function (string $t) use (&$buf) {
            foreach (array_chunk($buf[$t] ?? [], 100) as $c) {
                DB::table($t)->insert($c);
            }
            unset($buf[$t]);
        };
        $open = null;
        foreach (self::read($path, $h) as $t => $row) {
            if ($open !== null && $open !== $t) {
                $flush($open);
            }
            $open = $t;
            $row = json_decode($map(json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)), true);
            if ($t === 'counters') {
                // Nomor nota tidak boleh mundur, supaya tidak ada dua nota bernomor sama.
                $k = ['business_id' => $own, 'name' => mb_substr((string) $row['name'], 0, 60)];
                DB::table('counters')->insertOrIgnore($k + ['value' => 0]);
                DB::table('counters')->where($k)->where('value', '<', (int) $row['value'])->update(['value' => (int) $row['value']]);

                continue;
            }
            if ($t === 'gambar') {
                self::photo((string) ($row['url'] ?? ''), (string) ($row['data'] ?? ''));

                continue;
            }
            $keep = in_array($t, self::KEEP, true);
            if (! $keep && ! in_array($t, self::TABLES, true)) {
                continue; // bagian yang tidak dikenal versi ini
            }
            $cols[$t] ??= array_flip(Schema::getColumnListing($t));
            $row = array_intersect_key($row, $cols[$t]);
            foreach ($row as $k => $v) {
                is_array($v) && $row[$k] = json_encode($v);
            }
            if (isset($cols[$t]['business_id'])) {
                $row['business_id'] = $own;
            }
            if (isset($cols[$t]['rev'])) {
                $row['rev'] = $rev;
            }
            if ($t === 'journal_lines') {
                unset($row['id']);
            }
            if ($keep && ! ($row = self::keep($t, $row, $foreign, $have))) {
                continue;
            }
            if ($t === 'roles' && ! empty($row['locked'])) {
                $role ??= $row['id'];
            }
            if ($t === 'customers' && ($from = $stop[$row['id']] ?? $stop[$row['phone'] ?? ''] ?? null)) {
                $row['consent_marketing'] = 0;
                $row['consent_at'] = null;
                $row['consent_from'] = $from;
            }
            if ($t === 'users') {
                $old = $keepUsers[$row['id']] ?? null;
                foreach (['password', 'pin_key', 'pin_salt', 'pin_check'] as $k) {
                    $row[$k] = $old?->$k;
                }
                if (! empty($row['email']) && DB::table('users')->where('email', $row['email'])->exists()) {
                    $row['email'] = null;
                }
            }
            foreach (['orders' => 'token', 'bookings' => 'token', 'dining_tables' => 'qr_token'] as $x => $c) {
                if ($foreign && $t === $x && DB::table($t)->where($c, $row[$c])->exists()) {
                    $row[$c] = Str::random(strlen($row[$c]));
                }
            }
            $buf[$t][] = $row;
            $count[$t] = ($count[$t] ?? 0) + 1;
            count($buf[$t]) >= 500 && $flush($t);
        }
        $open !== null && $flush($open);

        self::people($me, $role, $keepUsers, $rev);
        self::guard($own);
        $sum = DB::table('journal_lines')->join('journals', 'journals.id', '=', 'journal_lines.journal_id')->where('journals.business_id', $own)->selectRaw('coalesce(sum(debit),0) d, coalesce(sum(credit),0) k')->first();
        (int) $sum->d === (int) $sum->k || throw new Fail('Pembukuan di berkas cadangan tidak seimbang. Tidak ada yang diubah.');

        if (is_array($h['pengaturan'] ?? null)) {
            $s = $h['pengaturan'];
            foreach (['payment_provider', 'edc_provider', 'ppob_provider', 'courier_provider', 'wa_provider', 'ai_provider'] as $k) {
                if (! $b->is_demo && ($s[$k] ?? '') === 'demo') {
                    unset($s[$k]); // pembayaran tiruan tidak boleh terbawa ke usaha sungguhan
                }
            }
            $b->settings = Settings::clean($s) + ['cost_method' => ($s['cost_method'] ?? '') === 'fifo' ? 'fifo' : 'rata', 'cost_method_since' => $s['cost_method_since'] ?? null];
            $b->type = in_array($h['jenis'] ?? '', ['toko', 'resto', 'jasa'], true) ? $h['jenis'] : $b->type;
        }
        $b->epoch = $b->epoch + 1;
        $b->save();
        Ctx::business()->refresh();
        Books::flush();
        $first = Outlet::where('active', true)->orderBy('id')->value('id') ?? throw new Fail('Berkas cadangan tidak punya outlet.');
        DB::table('devices')->where('business_id', $own)->whereNotIn('outlet_id', Outlet::select('id'))->update(['outlet_id' => $first, 'updated_at' => $now]);
        Audit::log('cadangan', 'Data dipulihkan dari cadangan '.($h['usaha'] ?? '').' tanggal '.($h['dibuat'] ?? '-').($foreign ? ' (berasal dari usaha lain)' : ''), ['warn' => true, 'data' => $count]);

        return ['ok' => true, 'rows' => array_sum($count), 'foreign' => $foreign];
    }

    /** Baris yang juga dicatat pihak lain. Yang belum selesai tidak boleh dikirim ulang hanya karena cadangan dipulihkan. */
    private static function keep(string $t, array $row, bool $foreign, array &$have): ?array
    {
        if ($t === 'audit_logs') {
            // Jejak audit sendiri masih ada. Dari usaha lain ditambahkan sekali saja.
            $have['audit'] ??= $foreign && ! DB::table($t)->where(['business_id' => Ctx::id(), 'action' => $row['action'], 'happened_at' => $row['happened_at'], 'summary' => $row['summary']])->exists();
            unset($row['id']);

            return $have['audit'] ? $row : null;
        }
        $have[$t] ??= array_flip(DB::table($t)->where('business_id', Ctx::id())->pluck('id')->all());
        if (isset($have[$t][$row['id']])) {
            return null;
        }
        $wait = ['payment_intents' => [['menunggu'], 'kedaluwarsa'], 'ppob_tx' => [['antre', 'menunggu'], 'gagal'], 'broadcasts' => [['jalan'], 'jeda'], 'broadcast_items' => [['antre', 'kirim'], 'lewati']][$t] ?? null;
        if ($wait && in_array($row['status'], $wait[0], true)) {
            $row['status'] = $wait[1];
            isset($row['message']) || $t !== 'ppob_tx' || $row['message'] = 'Dari cadangan, tidak dikirim ulang. Periksa di penyedia.';
        }
        if ($foreign) {
            foreach (['payment_intents' => 'external_id', 'ppob_tx' => 'ref_id', 'shipments' => 'reference', 'broadcast_items' => 'message_id'] as $x => $c) {
                if ($t === $x && $row[$c] !== null) {
                    $row[$c] = 'c-'.substr(hash('sha256', Ctx::id().$row[$c]), 0, 36);
                }
            }
        }

        return $row;
    }

    /** Pemilik yang memulihkan harus tetap bisa masuk sesudahnya. */
    private static function people($me, ?string $role, $old, int $rev): void
    {
        $role || throw new Fail('Berkas cadangan tidak punya peran Pemilik.');
        $set = ['role_id' => $role, 'active' => true, 'deleted_at' => null, 'rev' => $rev, 'email' => $me->email];
        $q = DB::table('users')->where('id', $me->id);
        if ($q->exists()) {
            $q->update($set);
        } else {
            DB::table('users')->insert($set + (array) $old[$me->id]);
        }
        DB::table('tokens')->where('business_id', Ctx::id())->whereNotNull('user_id')->whereNotIn('user_id', DB::table('users')->where('business_id', Ctx::id())->select('id'))->delete();
    }

    /** Berkas yang diutak-atik tidak boleh membuat data usaha ini menunjuk ke data usaha lain. */
    private static function guard(string $own): void
    {
        foreach ([...self::TABLES, 'payment_intents', 'ppob_tx', 'shipments', 'broadcast_items', 'chats', 'chat_messages'] as $t) {
            foreach (array_intersect_key(self::LINKS, array_flip(Schema::getColumnListing($t))) as $col => $ref) {
                $q = DB::table("$t as a")->join("$ref as r", 'r.id', '=', "a.$col")->where('r.business_id', '<>', $own);
                $t === 'journal_lines' ? $q->join('journals as j', 'j.id', '=', 'a.journal_id')->where('j.business_id', $own) : $q->where('a.business_id', $own);
                $q->exists() && throw new Fail('Berkas cadangan menunjuk ke data usaha lain. Tidak ada yang diubah.');
            }
        }
    }

    private static function photo(string $url, string $data): void
    {
        $p = ltrim($url, '/');
        $raw = base64_decode($data, true);
        if (! preg_match('#^gambar/'.Ctx::id().'/[A-Za-z0-9_\-]+\.jpg$#', $p) || Storage::disk('local')->exists($p) || ! $raw || strlen($raw) > 2_000_000 || (@getimagesizefromstring($raw)['mime'] ?? '') !== 'image/jpeg') {
            return;
        }
        Storage::disk('local')->put($p, $raw);
    }
}
