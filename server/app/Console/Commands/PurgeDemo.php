<?php

namespace App\Console\Commands;

use App\Models\Business;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PurgeDemo extends Command
{
    protected $signature = 'pos:bersih-demo';

    protected $description = 'Hapus usaha demo yang lebih tua dari 3 hari dan token yang sudah lewat';

    public function handle(): int
    {
        foreach (Business::where('is_demo', true)->where('created_at', '<', now()->subDays(3))->limit(50)->get() as $b) {
            DB::transaction(function () use ($b) {
                foreach (['order_items', 'payments', 'sync_ops', 'audit_logs', 'webhook_deliveries', 'counters'] as $t) {
                    DB::table($t)->where('business_id', $b->id)->delete();
                }
                $b->delete(); // tabel lain ikut terhapus lewat kunci asing
            });
        }
        DB::table('tokens')->whereNotNull('expires_at')->where('expires_at', '<', now()->subDay())->delete();

        return 0;
    }
}
