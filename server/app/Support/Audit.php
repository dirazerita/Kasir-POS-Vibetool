<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

class Audit
{
    public static function log(string $action, string $summary, array $o = []): void
    {
        DB::table('audit_logs')->insert([
            'business_id' => Ctx::business()->id,
            'outlet_id' => $o['outlet_id'] ?? Ctx::$device?->outlet_id,
            'user_id' => $o['user_id'] ?? Ctx::$user?->id,
            'approver_id' => $o['approver_id'] ?? null,
            'device_id' => Ctx::$device?->id,
            'action' => $action,
            'subject_type' => $o['subject_type'] ?? null,
            'subject_id' => $o['subject_id'] ?? null,
            'summary' => mb_substr($summary, 0, 500),
            'data' => isset($o['data']) ? json_encode($o['data']) : null,
            'warn' => $o['warn'] ?? false,
            'happened_at' => $o['at'] ?? now(),
        ]);
    }

    public static function rp(int $n): string
    {
        return ($n < 0 ? '-' : '').'Rp'.number_format(abs($n), 0, ',', '.');
    }
}
