<?php

namespace App\Console\Commands;

use App\Models\Business;
use App\Services\Broadcasts;
use App\Support\Ctx;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class SendMessages extends Command
{
    protected $signature = 'pos:promosi';

    protected $description = 'Kirim giliran pesan promosi berikutnya';

    public function handle(): int
    {
        foreach (DB::table('broadcasts')->where('status', 'jalan')->where('start_at', '<=', now())->distinct()->pluck('business_id') as $id) {
            try {
                Ctx::as(Business::find($id), fn () => Broadcasts::tick());
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return 0;
    }
}
