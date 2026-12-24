<?php

namespace App\Console\Commands;

use App\Models\Business;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentIntent;
use App\Services\Payments\Intents;
use App\Support\Ctx;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class CheckPayments extends Command
{
    protected $signature = 'pos:cek-bayar';

    protected $description = 'Tanyakan tagihan online yang belum ada kabarnya dan laporkan uang masuk yang tidak terpakai';

    public function handle(): int
    {
        $rows = DB::table('payment_intents')->where('provider', '!=', 'demo')->where('created_at', '>', now()->subDays(2))
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('status', 'menunggu')->where('created_at', '<', now()->subMinutes(5)))->orWhere(fn ($q) => $q->where('status', 'lunas')->where('paid_at', '<', now()->subMinutes(15))))
            ->orderBy('updated_at')->limit(100)->get(['id', 'business_id']);
        foreach ($rows as $r) {
            if (! $b = Business::find($r->business_id)) {
                continue;
            }
            try {
                Ctx::as($b, function () use ($r) {
                    $i = PaymentIntent::find($r->id);
                    if ($i->status === 'menunggu') {
                        $i->touch();
                        $i = Intents::refresh($i);
                    }
                    if ($i->status === 'lunas' && $i->paid_at?->lt(now()->subMinutes(15)) && ! Payment::where('intent_id', $i->id)->exists()) {
                        Intents::orphan($i, Order::find($i->order_id));
                    }
                });
            } catch (\Throwable $e) {
                $this->warn($r->id.': '.$e->getMessage());
            }
        }

        return 0;
    }
}
