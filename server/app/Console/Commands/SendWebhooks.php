<?php

namespace App\Console\Commands;

use App\Support\Fail;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class SendWebhooks extends Command
{
    protected $signature = 'pos:webhook';

    protected $description = 'Kirim pemberitahuan webhook yang antre';

    /** Tolak alamat jaringan dalam, supaya server tidak bisa disuruh membuka layanan internalnya sendiri. */
    public static function guard(string $url): string
    {
        $h = parse_url($url, PHP_URL_HOST);
        if (parse_url($url, PHP_URL_SCHEME) !== 'https' || ! $h) {
            throw new Fail('Alamat webhook harus https.');
        }
        $ips = filter_var($h, FILTER_VALIDATE_IP) ? [$h] : (gethostbynamel($h) ?: []);
        foreach ($ips as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                throw new Fail('Alamat webhook tidak boleh jaringan dalam.');
            }
        }

        return $ips[0] ?? '';
    }

    public function handle(): int
    {
        $rows = DB::table('webhook_deliveries as d')->join('webhooks as w', 'w.id', '=', 'd.webhook_id')->where('d.status', 'antre')->where('d.next_at', '<=', now())->orderBy('d.id')->limit(100)->get(['d.*', 'w.url', 'w.secret']);
        foreach ($rows as $d) {
            $n = $d->attempts + 1;
            try {
                $ip = self::guard($d->url);
                $ip !== '' || throw new Fail('Alamat tidak ditemukan.');
                $h = parse_url($d->url, PHP_URL_HOST);
                $port = parse_url($d->url, PHP_URL_PORT) ?: 443;
                $res = Http::timeout(10)->withOptions(['allow_redirects' => false, 'curl' => [CURLOPT_RESOLVE => ["$h:$port:$ip"]]])
                    ->withHeaders(['X-Kasir-Event' => $d->event, 'X-Kasir-Signature' => hash_hmac('sha256', $d->payload, decrypt($d->secret, false))])->withBody($d->payload, 'application/json')->post($d->url);
                $res->successful() || throw new \RuntimeException('kode '.$res->status());
                DB::table('webhook_deliveries')->where('id', $d->id)->update(['status' => 'terkirim', 'attempts' => $n, 'updated_at' => now()]);
            } catch (\Throwable $e) {
                DB::table('webhook_deliveries')->where('id', $d->id)->update(['attempts' => $n, 'status' => $n >= 8 ? 'gagal' : 'antre', 'last_error' => mb_substr($e->getMessage(), 0, 200), 'next_at' => now()->addMinutes(2 ** $n), 'updated_at' => now()]);
            }
        }
        DB::table('webhook_deliveries')->where('created_at', '<', now()->subDays(30))->delete();

        return 0;
    }
}
