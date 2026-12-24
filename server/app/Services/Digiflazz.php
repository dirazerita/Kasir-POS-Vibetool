<?php

namespace App\Services;

use App\Support\Ctx;
use App\Support\Fail;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/** developer.digiflazz.com/api/buyer. Permintaan dengan ref_id yang sama tidak pernah membeli dua kali. */
class Digiflazz
{
    private array $k;

    public function __construct(private bool $test = false)
    {
        $this->k = Ctx::business()->secrets['digiflazz'] ?? [];
        ! empty($this->k['username']) && ! empty($this->k['api_key']) || throw new Fail('Isi username dan API key Digiflazz dulu di Pengaturan.');
    }

    private function post(string $path, array $body, string $salt): array
    {
        try {
            $r = Http::acceptJson()->timeout(45)->connectTimeout(10)->post("https://api.digiflazz.com/v1/$path", ['username' => $this->k['username'], 'sign' => md5($this->k['username'].$this->k['api_key'].$salt)] + $body);
        } catch (ConnectionException) {
            return ['status' => 'Pending', 'message' => 'Digiflazz belum menjawab'];
        }
        $d = $r->json('data');
        // Jawaban yang tidak dikenali bukan berarti gagal: uangnya mungkin sudah terpotong, jadi ditanyakan lagi nanti.
        return is_array($d) ? $d : ['status' => 'Pending', 'message' => 'Jawaban Digiflazz tidak dikenali (kode '.$r->status().')', 'http' => $r->status()];
    }

    public function balance(): int
    {
        $d = $this->post('cek-saldo', ['cmd' => 'deposit'], 'depo');

        return isset($d['deposit']) ? (int) $d['deposit'] : throw new Fail('Digiflazz menolak: '.mb_substr((string) ($d['message'] ?? 'periksa username, API key, dan alamat IP server'), 0, 150));
    }

    /** Daftar harga hanya boleh diminta sekali per lima menit. */
    public function products(string $kind): array
    {
        return Cache::remember('digiflazz|'.Ctx::id()."|$kind", 600, function () use ($kind) {
            $d = $this->post('price-list', ['cmd' => $kind === 'pascabayar' ? 'pasca' : 'prepaid'], 'pricelist');
            array_is_list($d) && $d || throw new Fail('Daftar harga belum bisa diambil: '.mb_substr((string) ($d['message'] ?? 'coba lagi nanti'), 0, 150));

            return array_map(fn ($x) => ['sku' => $x['buyer_sku_code'], 'name' => $x['product_name'], 'category' => $x['category'] ?? '', 'brand' => $x['brand'] ?? '', 'price' => (int) ($x['price'] ?? 0), 'admin' => (int) ($x['admin'] ?? 0), 'commission' => (int) ($x['commission'] ?? 0),
                'active' => ($x['buyer_product_status'] ?? false) && ($x['seller_product_status'] ?? false)], $d);
        });
    }

    public function plnName(string $no): ?string
    {
        return $this->post('inquiry-pln', ['customer_no' => $no], $no)['name'] ?? null;
    }

    public function inquiry(string $ref, string $sku, string $no): array
    {
        return self::norm($this->post('transaction', ['commands' => 'inq-pasca', 'buyer_sku_code' => $sku, 'customer_no' => $no, 'ref_id' => $ref] + ($this->test ? ['testing' => true] : []), $ref));
    }

    public function buy(string $ref, string $sku, string $no, string $kind, int $max): array
    {
        return self::norm($this->post('transaction', ['buyer_sku_code' => $sku, 'customer_no' => $no, 'ref_id' => $ref] + ($kind === 'pascabayar' ? ['commands' => 'pay-pasca'] : ['max_price' => $max]) + ($this->test ? ['testing' => true] : []), $ref));
    }

    /** Untuk prabayar, mengirim ulang ref_id yang sama adalah cara resmi menanyakan status. */
    public function status(string $ref, string $sku, string $no, string $kind): array
    {
        return self::norm($this->post('transaction', ['buyer_sku_code' => $sku, 'customer_no' => $no, 'ref_id' => $ref] + ($kind === 'pascabayar' ? ['commands' => 'status-pasca'] : []) + ($this->test ? ['testing' => true] : []), $ref));
    }

    public static function norm(array $d): array
    {
        $st = match (strtolower((string) ($d['status'] ?? ''))) {
            'sukses' => 'sukses',
            'gagal' => 'gagal',
            default => 'menunggu',
        };

        return ['status' => $st, 'message' => mb_substr((string) ($d['message'] ?? ''), 0, 250), 'sn' => mb_substr((string) ($d['sn'] ?? ''), 0, 290) ?: null, 'cost' => (int) ($d['price'] ?? 0), 'name' => $d['customer_name'] ?? null,
            'admin' => (int) ($d['admin'] ?? 0), 'sell' => (int) ($d['selling_price'] ?? 0), 'desc' => $d['desc'] ?? null];
    }
}
