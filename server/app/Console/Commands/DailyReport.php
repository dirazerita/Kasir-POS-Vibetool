<?php

namespace App\Console\Commands;

use App\Models\Business;
use App\Models\Outlet;
use App\Services\Reports;
use App\Support\Audit;
use App\Support\Ctx;
use App\Support\Settings;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

class DailyReport extends Command
{
    protected $signature = 'pos:laporan {--paksa : kirim sekarang tanpa melihat jam}';

    protected $description = 'Kirim laporan harian lewat email ke pemilik yang mengisinya di pengaturan';

    public static function text(string $date): string
    {
        $f = ['from' => $date, 'to' => $date, 'outlets' => Outlet::pluck('id')->all()];
        $r = Reports::ringkasan($f);
        $rp = fn ($n) => Audit::rp((int) $n);
        $t = Ctx::business()->name.", $date\n\nPenjualan bersih: {$rp($r['net_sales'])}\nTransaksi: {$r['n']}, rata-rata {$rp($r['average'])}\nLaba kotor: {$rp($r['margin'])}\nDiskon: {$rp($r['discount'])}\nRefund: {$rp($r['refund'])} ({$r['refund_count']}), void: {$r['void_count']}\n\nCara bayar:\n";
        foreach (Reports::pembayaran($f) as $p) {
            $t .= "- {$p['method']}: {$rp($p['amount'])}\n";
        }
        $t .= "\nTerlaris:\n";
        foreach (array_slice(Reports::produk($f), 0, 5) as $p) {
            $t .= '- '.$p['name'].': '.($p['qty_m'] / 1000)." terjual, {$rp($p['net'])}\n";
        }
        $in = Reports::insights($f);
        if ($in) {
            $t .= "\nPerlu dilihat:\n";
            foreach (array_slice($in, 0, 6) as $i) {
                $t .= "- {$i['title']}. {$i['text']}\n";
            }
        }

        return $t;
    }

    public function handle(): int
    {
        foreach (Business::where('is_demo', false)->cursor() as $b) {
            $s = array_merge(Settings::DEFAULTS, $b->settings ?? []);
            $to = array_filter(array_map('trim', explode(',', (string) $s['report_email'])), fn ($e) => filter_var($e, FILTER_VALIDATE_EMAIL));
            $l = now()->setTimezone($s['timezone']);
            if (! $to || (! $this->option('paksa') && $l->hour !== 6)) {
                continue;
            }
            $date = $l->subDay()->toDateString();
            if (! $this->option('paksa') && ! cache()->add("laporan|{$b->id}|$date", 1, now()->addDays(2))) {
                continue;
            }
            Ctx::as($b, fn () => Mail::raw(self::text($date), fn ($m) => $m->to($to)->subject("Laporan {$b->name} $date")));
            $this->info("Terkirim untuk {$b->name}");
        }

        return 0;
    }
}
