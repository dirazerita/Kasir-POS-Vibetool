<?php

namespace App\Console\Commands;

use App\Models\Business;
use App\Models\PpobTx;
use App\Services\Ppob;
use App\Support\Audit;
use App\Support\Ctx;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class CheckPpob extends Command
{
    protected $signature = 'pos:ppob';

    protected $description = 'Beli PPOB yang tertunda dan tanyakan yang belum ada kabarnya';

    public function handle(): int
    {
        foreach (DB::table('ppob_tx')->whereIn('status', ['antre', 'menunggu'])->where('next_at', '<=', now())->where('created_at', '>', now()->subDays(7))->orderBy('next_at')->limit(60)->get(['id', 'business_id', 'created_at', 'attempts']) as $r) {
            try {
                Ctx::as(Business::find($r->business_id), function () use ($r) {
                    $t = Ppob::run(PpobTx::find($r->id));
                    if ($t->status === 'menunggu' && $t->created_at->lt(now()->subHours(6)) && ! DB::table('audit_logs')->where('business_id', $r->business_id)->where('action', 'ppob_lama')->where('subject_id', $t->id)->exists()) {
                        Audit::log('ppob_lama', "PPOB untuk {$t->customer_no} belum ada kabar lebih dari 6 jam. Tanyakan ke penyedia dengan kode {$t->ref_id}.", ['outlet_id' => $t->outlet_id, 'subject_type' => 'ppob', 'subject_id' => $t->id, 'warn' => true]);
                    }
                });
            } catch (\Throwable $e) {
                $this->warn($r->id.': '.$e->getMessage());
            }
        }

        return 0;
    }
}
