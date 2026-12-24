<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Device;
use App\Models\Order;
use App\Models\Role;
use App\Models\Stock;
use App\Models\User;
use App\Support\Ctx;
use App\Support\Fail;
use App\Support\Perm;
use App\Support\Pin;
use App\Support\Settings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class SyncService
{
    /** Jenis operasi dan hak yang diperlukan (salah satu). */
    public const OPS = [
        'order.put' => ['kasir.jual', 'meja'],
        'order.status' => ['kasir.jual', 'meja', 'dapur'],
        'order.cancel' => ['kasir.jual', 'meja'],
        'order.deposit' => ['kasir.jual'],
        'sale.create' => ['kasir.jual'],
        'sale.void' => ['kasir.jual'],
        'sale.refund' => ['kasir.jual'],
        'shift.open' => ['kasir.shift'],
        'shift.close' => ['kasir.shift'],
        'cash.move' => ['kasir.kas', 'kasir.shift'],
        'customer.save' => ['pelanggan.ubah', 'kasir.jual'],
        'debt.pay' => ['pelanggan.piutang', 'kasir.jual'],
        'attendance' => [],
        'product.off' => ['kasir.jual', 'dapur', 'produk.ubah'],
    ];

    /**
     * Terima operasi dari perangkat. Tiap operasi punya transaksi database sendiri dan nomor unik:
     * kiriman ulang mendapat jawaban yang sama tanpa dikerjakan lagi.
     */
    public static function push(Device $dev, array $ops): array
    {
        $out = [];
        $stop = false;
        foreach ($ops as $op) {
            $id = strtolower((string) ($op['id'] ?? ''));
            if ($stop) {
                // Urutan dijaga: tutup shift tidak boleh mendahului penjualan yang masih harus dicoba lagi.
                $out[] = ['id' => $op['id'] ?? null, 'status' => 'coba_lagi', 'error' => 'Menunggu catatan sebelumnya.'];

                continue;
            }
            if (! Str::isUuid($id) || ! isset(self::OPS[$op['type'] ?? '']) || ! is_string($op['payload'] ?? null)) {
                $out[] = ['id' => $op['id'] ?? null, 'status' => 'ditolak', 'error' => 'Operasi tidak dikenal.'];

                continue;
            }
            // Pesanan yang diterima lewat jaringan lokal bisa sampai ke sini sebelum perangkat asalnya mengirimnya.
            if (! empty($op['lan']) && in_array($op['type'], ['order.status', 'order.cancel', 'order.deposit', 'sale.void', 'sale.refund'], true)
                && ! Order::whereKey(json_decode($op['payload'], true)['order_id'] ?? '')->exists() && ! DB::table('sync_ops')->where('id', $id)->exists()) {
                $out[] = ['id' => $id, 'status' => 'tunggu', 'error' => 'Menunggu perangkat asal mengirim pesanannya.'];

                continue;
            }
            try {
                $out[] = DB::transaction(function () use ($dev, $op, $id) {
                    Ctx::clearRev();
                    if ($old = DB::table('sync_ops')->where('id', $id)->first()) {
                        if ($old->business_id !== Ctx::id()) {
                            throw new Fail('Nomor operasi sudah dipakai.');
                        }

                        return ['id' => $id, 'status' => $old->status, 'error' => $old->error, 'result' => json_decode($old->result ?? 'null', true)];
                    }
                    $actor = self::actor($op, $id);
                    $res = self::run($op['type'], json_decode($op['payload'], true) ?? [], $actor);
                    self::record($dev, $op, $id, 'ok', $res, null);

                    return ['id' => $id, 'status' => 'ok', 'result' => $res];
                }, 3);
            } catch (\Throwable $e) {
                if (! $e instanceof Fail && ! self::hopeless($e, $id)) {
                    // Kesalahan server: perangkat menyimpan operasi ini dan mencoba lagi.
                    Log::error('sync '.$op['type'].' '.$id.': '.$e->getMessage(), ['exception' => $e]);
                    $out[] = ['id' => $id, 'status' => 'coba_lagi', 'error' => 'Server sedang bermasalah, akan dicoba lagi.'];
                    $stop = true;

                    continue;
                }
                $why = $e instanceof Fail ? $e->getMessage() : 'Server gagal memproses catatan ini. Datanya masih aman di perangkat.';
                $e instanceof Fail || Log::error('sync '.$op['type'].' '.$id.' ditolak: '.$e->getMessage(), ['exception' => $e]);
                try {
                    DB::transaction(function () use ($dev, $op, $id, $why) {
                        if (! DB::table('sync_ops')->where('id', $id)->exists()) {
                            self::record($dev, $op, $id, 'ditolak', null, $why);
                        }
                    }, 3);
                    $out[] = ['id' => $id, 'status' => 'ditolak', 'error' => $why];
                } catch (\Throwable $x) {
                    Log::error("sync $id: penolakan belum tercatat, {$x->getMessage()}");
                    $out[] = ['id' => $id, 'status' => 'coba_lagi', 'error' => 'Server sedang bermasalah, akan dicoba lagi.'];
                    $stop = true;
                }
            } finally {
                Ctx::clearRev();
                Ctx::$user = null;
            }
        }

        return $out;
    }

    /** Isi yang tidak muat di database, atau catatan yang sudah gagal belasan kali, tidak boleh menahan antrean selamanya. */
    private static function hopeless(\Throwable $e, string $id): bool
    {
        if ($e instanceof \Illuminate\Database\QueryException && str_starts_with((string) $e->getCode(), '22')) {
            return true;
        }
        \Illuminate\Support\Facades\Cache::add("gagal|$id", 0, 86400);

        return \Illuminate\Support\Facades\Cache::increment("gagal|$id") >= 15;
    }

    private static function record(Device $dev, array $op, string $id, string $status, ?array $res, ?string $err): void
    {
        DB::table('sync_ops')->insert(['id' => $id, 'business_id' => Ctx::id(), 'device_id' => $dev->id, 'user_id' => Str::isUuid($op['user_id'] ?? '') ? $op['user_id'] : null, 'type' => $op['type'], 'status' => $status,
            'payload' => $op['payload'], 'result' => $res === null ? null : json_encode($res), 'error' => $err ? mb_substr($err, 0, 500) : null, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** Pelaku dibuktikan dengan tanda tangan kunci PIN-nya atas isi operasi. */
    private static function actor(array $op, string $id): User
    {
        $u = User::with('role')->find($op['user_id'] ?? '');
        if (! Pin::valid($u, "op|$id|{$op['type']}|".hash('sha256', $op['payload']), $op['proof'] ?? null)) {
            throw new Fail('Tanda tangan pelaku tidak cocok. PIN mungkin sudah diganti, masuk ulang lalu kirim lagi.');
        }
        $need = self::OPS[$op['type']];
        if ($need && ! array_filter($need, fn ($p) => $u->can_do($p))) {
            throw new Fail("{$u->name} tidak punya hak untuk ini.");
        }
        Ctx::$user = $u;

        return $u;
    }

    private static function run(string $type, array $d, User $u): array
    {
        return match ($type) {
            'order.put' => self::order(SaleService::put($d, $u)),
            'order.status' => self::order(SaleService::setStatus($d, $u)),
            'order.cancel' => self::order(SaleService::cancel($d, $u)),
            'order.deposit' => self::order(SaleService::deposit($d, $u)),
            'sale.create' => self::order(SaleService::complete($d, $u)),
            'sale.void' => self::order(SaleService::void($d, $u)),
            'sale.refund' => SaleService::refund($d, $u)->toArray(),
            'shift.open' => ShiftService::open($d, $u)->toArray(),
            'shift.close' => ShiftService::close($d, $u)->toArray(),
            'cash.move' => ShiftService::move($d, $u)->toArray(),
            'customer.save' => self::customer($d),
            'debt.pay' => self::debt($d, $u),
            'attendance' => StaffService::clock($d, $u)->toArray(),
            'product.off' => self::off($d),
        };
    }

    private static function off(array $d): array
    {
        $p = \App\Models\Product::find($d['product_id'] ?? '') ?? throw new Fail('Produk tidak ditemukan.');
        $outlet = Ctx::$device->outlet_id;
        $off = array_values(array_diff($p->off_outlets ?? [], [$outlet]));
        if (! empty($d['off'])) {
            $off[] = $outlet;
        }
        $p->update(['off_outlets' => $off ?: null]);

        return ['id' => $p->id];
    }

    private static function customer(array $d): array
    {
        $c = Customer::find($d['id'] ?? '');
        $f = collect($d)->only(['name', 'phone', 'email', 'birthday', 'address', 'note', 'consent_marketing', 'member_no'])->map(fn ($v) => $v === '' ? null : $v)->all();
        foreach (['name' => 100, 'email' => 150, 'address' => 250, 'note' => 500, 'member_no' => 30] as $k => $n) {
            isset($f[$k]) && $f[$k] = mb_substr((string) $f[$k], 0, $n);
        }
        if (trim((string) ($f['name'] ?? $c?->name)) === '') {
            throw new Fail('Nama pelanggan wajib diisi.');
        }
        if (! empty($f['phone'])) {
            $f['phone'] = \App\Support\Phone::norm($f['phone']);
            if (! $c && ($dup = Customer::where('phone', $f['phone'])->first())) {
                // Bisa terjadi saat dua perangkat offline. Tetap disimpan, pemilik menggabungkannya dari kantor.
                \App\Support\Audit::log('pelanggan_ganda', "Pelanggan {$f['name']} punya nomor yang sama dengan {$dup->name}", ['subject_type' => 'customer', 'subject_id' => $d['id'], 'warn' => true]);
            }
        }
        $c ? $c->update($f) : $c = Customer::create(['id' => $d['id']] + $f);

        return $c->refresh()->toArray();
    }

    private static function debt(array $d, User $u): array
    {
        $amt = (int) ($d['amount'] ?? 0);
        $m = $d['method'] ?? 'tunai';
        if ($amt <= 0 || ! in_array($m, ['tunai', 'transfer', 'qris', 'kartu', 'ewallet'], true)) {
            throw new Fail('Pembayaran piutang tidak sah.');
        }
        $id = $d['id'] ?? '';
        $left = Ledger::add($d['customer_id'] ?? '', 'piutang', -$amt, "cicil|$id", ['ref_type' => 'cicil', 'ref_id' => $id, 'method' => $m, 'note' => $d['note'] ?? null]);
        $name = Customer::whereKey($d['customer_id'])->value('name');
        $outlet = Ctx::$device?->outlet_id;
        Books::post("cicil|$id", Settings::today(\App\Models\Outlet::find($outlet)), "Cicilan piutang $name", [Books::cashAccount($m) => $amt, '1103' => -$amt], $outlet, 'cicil', $id);
        if ($m === 'tunai' && ! empty($d['shift_id'])) {
            $s = \App\Models\Shift::whereNull('closed_at')->find($d['shift_id']) ?? throw new Fail('Shift sudah ditutup.');
            \App\Models\CashMove::create(['id' => $id, 'shift_id' => $s->id, 'type' => 'masuk', 'amount' => $amt, 'reason' => "Cicilan piutang $name", 'user_id' => $u->id]);
        }

        return ['id' => $id, 'debt' => $left];
    }

    public static function order(Order $o): array
    {
        return $o->loadMissing('items', 'payments')->makeHidden(['cogs', 'rev'])->toArray();
    }

    // ------------------------------------------------------------------ tarik

    private const LIMIT = 500;

    /**
     * Perubahan sejak kursor. Kursor per tabel "rev:id", jadi impor ribuan produk dalam satu revisi pun terkirim habis.
     * Harga modal tidak pernah dikirim ke perangkat kasir.
     */
    public static function pull(Device $dev, array $cursors): array
    {
        $outlet = $dev->outlet_id;
        $s = Settings::for(\App\Models\Outlet::find($outlet));
        $since = now()->subDays(max(14, (int) $s['refund_days']))->toDateString();
        $q = [
            'outlets' => \App\Models\Outlet::query(),
            'roles' => Role::query(),
            'users' => User::query(),
            'categories' => \App\Models\Category::query(),
            'stations' => \App\Models\Station::query(),
            'price_levels' => \App\Models\PriceLevel::query(),
            'modifier_groups' => \App\Models\ModifierGroup::query(),
            'products' => \App\Models\Product::query(),
            'stocks' => Stock::where('outlet_id', $outlet),
            'customer_tiers' => \App\Models\CustomerTier::query(),
            'customers' => Customer::query(),
            'customer_packages' => \App\Models\CustomerPackage::query(),
            'promos' => \App\Models\Promo::query(),
            'dining_tables' => \App\Models\DiningTable::where('outlet_id', $outlet),
            'bookings' => \App\Models\Booking::where('outlet_id', $outlet)->where('starts_at', '>=', now()->subDays(2)),
            'shifts' => \App\Models\Shift::where('outlet_id', $outlet)->where('opened_at', '>=', now()->subDays(14)),
            'cash_moves' => \App\Models\CashMove::where('created_at', '>=', now()->subDays(14))->whereIn('shift_id', \App\Models\Shift::where('outlet_id', $outlet)->select('id')),
            'orders' => Order::with('items', 'payments')->where('outlet_id', $outlet)->where(fn ($w) => $w->where('status', 'buka')->orWhere('business_date', '>=', $since)->orWhere('updated_at', '>=', now()->subDays(2))),
            'refunds' => \App\Models\Refund::where('outlet_id', $outlet)->where('business_date', '>=', $since),
        ];
        $data = [];
        $more = false;
        foreach ($q as $t => $b) {
            [$rev, $id] = array_pad(explode(':', (string) ($cursors[$t] ?? '0:'), 2), 2, '');
            $rev = (int) $rev;
            $rows = $b->withTrashed()->where(fn ($w) => $w->where('rev', '>', $rev)->orWhere(fn ($x) => $x->where('rev', $rev)->where('id', '>', $id)))
                ->orderBy('rev')->orderBy('id')->limit(self::LIMIT)->get();
            if ($rows->isEmpty()) {
                continue;
            }
            $last = $rows->last();
            $cursors[$t] = $last->rev.':'.$last->id;
            $more = $more || $rows->count() === self::LIMIT;
            $data[$t] = $rows->map(fn ($r) => $r->trashed() ? ['id' => $r->id, '_del' => 1] : self::row($t, $r))->all();
        }

        return ['cursors' => $cursors, 'more' => $more, 'data' => $data];
    }

    private static function row(string $t, $r): array
    {
        return match ($t) {
            'products' => $r->makeHidden(['cost', 'commission_bp', 'commission_amount', 'consignor_id', 'rev', 'created_at', 'updated_at'])->toArray(),
            'stocks' => ['id' => $r->id, 'product_id' => $r->product_id, 'qty_m' => $r->qty_m],
            'users' => ['id' => $r->id, 'name' => $r->name, 'role_id' => $r->role_id, 'active' => $r->active, 'outlet_ids' => $r->outlet_ids, 'pin_salt' => $r->pin_salt, 'pin_check' => $r->pin_check],
            'orders' => self::order($r),
            'refunds' => $r->makeHidden(['cogs', 'rev'])->toArray(),
            'shifts' => $r->makeHidden(['rev'])->toArray(),
            default => $r->makeHidden(['rev'])->toArray(),
        };
    }
}
