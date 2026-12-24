<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\CustomerTier;
use App\Models\GiftCard;
use App\Models\LedgerEntry;
use App\Models\Voucher;
use App\Support\Ctx;
use App\Support\Fail;

/** Piutang, poin, saldo pelanggan, kartu hadiah, dan voucher. Semuanya mengunci baris sebelum mengubah. */
class Ledger
{
    private const COL = ['piutang' => 'debt', 'poin' => 'points', 'saldo' => 'store_credit'];

    public static function add(string $customerId, string $kind, int $amount, string $uniq, array $o = []): int
    {
        $uniq = Ctx::id().'|'.$uniq;
        if ($amount === 0 || LedgerEntry::where('uniq', $uniq)->exists()) {
            return 0;
        }
        $c = Customer::withTrashed()->lockForUpdate()->find($customerId) ?? throw new Fail('Pelanggan tidak ditemukan.');
        $col = self::COL[$kind];
        $new = $c->$col + $amount;
        if ($new < 0 && empty($o['allow_negative'])) {
            throw new Fail(['piutang' => 'Pembayaran melebihi piutang.', 'poin' => 'Poin tidak cukup.', 'saldo' => 'Saldo tidak cukup.'][$kind]);
        }
        $c->$col = $new;
        $c->save();
        LedgerEntry::create(['customer_id' => $c->id, 'kind' => $kind, 'amount' => $amount, 'balance' => $new, 'uniq' => $uniq,
            'ref_type' => $o['ref_type'] ?? null, 'ref_id' => $o['ref_id'] ?? null, 'method' => $o['method'] ?? null, 'note' => $o['note'] ?? null,
            'due_date' => $o['due_date'] ?? null, 'user_id' => Ctx::$user?->id]);

        return $new;
    }

    public static function giftCard(string $code, int $amount): GiftCard
    {
        $g = GiftCard::where('code', strtoupper(trim($code)))->lockForUpdate()->first();
        if (! $g || ! $g->active) {
            throw new Fail('Kartu hadiah tidak ditemukan.');
        }
        if ($amount < 0 && $g->expires_on && $g->expires_on->isPast() && ! $g->expires_on->isToday()) {
            throw new Fail('Kartu hadiah sudah kedaluwarsa.');
        }
        if ($g->balance + $amount < 0) {
            throw new Fail('Saldo kartu hadiah tinggal '.\App\Support\Audit::rp($g->balance).'.');
        }
        $g->balance += $amount;
        $g->save();

        return $g;
    }

    /** Nilai voucher untuk belanja $net. Bila $use, kuotanya langsung dipakai. */
    public static function voucher(string $code, int $net, ?string $customerId, string $date, bool $use = false): array
    {
        $q = Voucher::where('code', strtoupper(trim($code)));
        $v = $use ? $q->lockForUpdate()->first() : $q->first();
        $why = match (true) {
            ! $v || ! $v->active => 'Voucher tidak ditemukan.',
            $v->starts_on && $date < $v->starts_on->toDateString() => 'Voucher belum berlaku.',
            $v->ends_on && $date > $v->ends_on->toDateString() => 'Voucher sudah lewat masa berlakunya.',
            $v->quota > 0 && $v->used >= $v->quota => 'Kuota voucher sudah habis.',
            $v->customer_id && $v->customer_id !== $customerId => 'Voucher ini milik pelanggan lain.',
            $net < $v->min_total => 'Belanja minimal '.\App\Support\Audit::rp($v->min_total).' untuk voucher ini.',
            default => null,
        };
        if ($why) {
            throw new Fail($why);
        }
        $amount = $v->type === 'persen' ? Cart::mulDiv($net, min(10000, $v->value), 10000) : min($v->value, $net);
        if ($v->max_discount > 0) {
            $amount = min($amount, $v->max_discount);
        }
        if ($use) {
            $v->used++;
            $v->save();
        }

        return ['voucher' => $v, 'amount' => $amount];
    }

    /** Naikkan tingkat member sesuai total belanja. */
    public static function retier(Customer $c): void
    {
        $t = CustomerTier::where('min_spend', '<=', $c->total_spend)->orderByDesc('min_spend')->first();
        $cur = $c->tier_id ? CustomerTier::find($c->tier_id) : null;
        if ($t && (! $cur || $t->min_spend > $cur->min_spend)) {
            $c->tier_id = $t->id;
        }
    }
}
