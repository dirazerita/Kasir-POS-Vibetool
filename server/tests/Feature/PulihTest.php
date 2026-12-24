<?php

namespace Tests\Feature;

use App\Http\Controllers\AuthController;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\Product;
use App\Services\BackupService;
use App\Services\CostMethod;
use App\Services\Reports;
use App\Support\Ctx;
use App\Support\Settings;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Cadangan dan pemulihan: usaha lain tidak boleh tersentuh, dan pemulihan yang gagal tidak mengubah apa pun. */
class PulihTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function dump(): string
    {
        $s = '';
        BackupService::write(function ($x) use (&$s) { $s .= $x; });

        return $s;
    }

    private function berkas(string $isi): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('cadangan.json', $isi);
    }

    private function pulihkan(string $isi, array $o = [])
    {
        $u = Ctx::business();
        $r = $this->as($this->owner)->post('/api/restore', $o + ['file' => $this->berkas($isi), 'password' => 'rahasia123', 'name' => $u->name], ['Accept' => 'application/json']);
        Ctx::set($u->refresh());

        return $r;
    }

    private function isi(string $biz): array
    {
        $out = [];
        foreach (BackupService::TABLES as $t) {
            $q = $t === 'journal_lines' ? DB::table($t)->whereIn('journal_id', DB::table('journals')->where('business_id', $biz)->select('id')) : DB::table($t)->where('business_id', $biz);
            $out[$t] = $q->orderBy('id')->get()->map(function ($r) use ($t) {
                unset($r->rev);
                if ($t === 'journal_lines') {
                    unset($r->id);
                }

                return (array) $r;
            })->all();
        }

        return $out;
    }

    private function ramai(): Product
    {
        $this->boot();
        CostMethod::switch('fifo');
        $this->openShift();
        $p = $this->product(['price' => 20000, 'image' => '/gambar/'.Ctx::id().'/abc.jpg'], 50, 9000);
        ob_start();
        imagejpeg(imagecreatetruecolor(4, 4));
        Storage::disk('local')->put('gambar/'.Ctx::id().'/abc.jpg', ob_get_clean());
        $c = Customer::create(['name' => 'Sari "Ayu" \\ Dewi', 'phone' => '62811']);
        $this->ok($this->op('sale.create', $this->sale([[$p, 3]], ['customer_id' => $c->id])));

        return $p;
    }

    public function test_pulih_ke_usaha_yang_sama_persis_dan_perangkat_diminta_ulang(): void
    {
        $p = $this->ramai();
        $a = Ctx::business();
        // Usaha lain di server yang sama
        $lain = AuthController::build(['business' => 'Lain', 'name' => 'B', 'email' => 'b@uji.test', 'password' => 'rahasia123', 'pin' => '739164', 'settings' => []], false)->business_id;
        $punyaLain = $this->isi($lain);
        Ctx::set($a);
        $file = $this->dump();
        $this->assertStringNotContainsString('pin_salt', $file);
        $this->assertStringNotContainsString('password', $file);
        $dulu = $this->isi($a->id);
        $laba = Reports::laba_rugi($f = ['from' => Settings::today(), 'to' => Settings::today(), 'outlets' => [$this->outlet->id]]);

        $this->ok($this->op('sale.create', $this->sale([[$p, 5]])));
        Product::create(['name' => 'Sesudah cadangan', 'price' => 1]);
        CostMethod::switch('rata');
        $p->update(['price' => 1]);

        $cek = $this->as($this->owner)->post('/api/restore/check', ['file' => $this->berkas($file)], ['Accept' => 'application/json'])->assertOk()->json();
        $this->assertTrue($cek['same']);
        $this->assertSame(['label' => 'Penjualan', 'file' => 1, 'now' => 2], $cek['rows'][3]);
        Ctx::set($a);
        $this->pulihkan($file)->assertOk()->assertJsonPath('foreign', false);
        $this->assertEquals($dulu, $this->isi($a->id));
        $this->assertEquals($punyaLain, $this->isi($lain));
        $this->assertSame('fifo', Settings::for()['cost_method']);
        $this->assertEquals($laba, Reports::laba_rugi($f));
        $this->assertBooksOf($a->id);
        $this->assertSame(1, $a->epoch);
        // PIN dan sesi pemilik tetap berlaku, dan perangkat tetap bisa berjualan.
        $this->owner->refresh()->load('role');
        $pull = $this->withToken($this->deviceToken)->postJson('/api/sync/pull', ['cursors' => []])->assertOk();
        $pull->assertJsonPath('epoch', 1);
        Ctx::set($a);
        $this->ok($this->op('sale.create', $this->sale([[Product::find($p->id), 1]], [], 'qris'), $this->owner));
        // Keadaan sebelum dipulihkan tersimpan dan bisa dikembalikan.
        $s = $this->as($this->owner)->getJson('/api/restore/snapshots')->assertOk()->json();
        $this->assertCount(1, $s);
        Ctx::set($a);
        $this->as($this->owner)->postJson('/api/restore', ['snapshot' => $s[0]['name'], 'password' => 'rahasia123', 'name' => 'Uji'])->assertOk();
        Ctx::set($a);
        $this->assertSame(1, Product::where('name', 'Sesudah cadangan')->count());
    }

    private function assertBooksOf(string $biz): void
    {
        $this->assertSame(0, (int) DB::table('journal_lines')->sum(DB::raw('debit - credit')));
        $this->assertSame((int) DB::table('stock_movements')->where('business_id', $biz)->sum('value'), $this->balance('1104'));
    }

    public function test_yang_sudah_berhenti_promosi_tidak_hidup_lagi(): void
    {
        $this->boot();
        $a = Customer::create(['name' => 'Ani', 'phone' => '62811', 'consent_marketing' => true]);
        $b = Customer::create(['name' => 'Budi', 'phone' => '62812', 'consent_marketing' => true]);
        $isi = $this->dump();
        \App\Services\Broadcasts::optOut($a, 'tautan berhenti');
        $this->pulihkan($isi)->assertOk();
        $this->assertFalse(Customer::find($a->id)->consent_marketing);
        $this->assertTrue(Customer::find($b->id)->consent_marketing);
    }

    public function test_berkas_usaha_lain_ditulis_dengan_nomor_baru(): void
    {
        $p = $this->ramai();
        $a = Ctx::business();
        $file = $this->dump();
        $asli = $this->isi($a->id);
        $total = Order::sum('total');
        $this->boot();
        $b = Ctx::business();
        $r = $this->pulihkan($file)->assertOk()->assertJsonPath('foreign', true);
        $this->assertEquals($asli, $this->isi($a->id), 'usaha asal tidak berubah');
        $this->assertEquals($total, Order::sum('total'));
        $q = Product::where('name', $p->name)->sole();
        $this->assertNotSame($p->id, $q->id);
        $this->assertStringStartsWith('/gambar/'.$b->id.'/', $q->image);
        Storage::disk('local')->assertExists(ltrim($q->image, '/'));
        $this->assertSame(47000, (int) DB::table('stocks')->where('product_id', $q->id)->value('qty_m'));
        $this->assertSame('Sari "Ayu" \\ Dewi', Customer::sole()->name);
        $this->assertSame(1, DB::table('users')->where('business_id', $b->id)->where('email', $this->owner->email)->count());
        $this->assertSame(Outlet::value('id'), DB::table('devices')->where('business_id', $b->id)->value('outlet_id'));
        $this->assertBooksOf($b->id);
        // Tidak ada nomor milik usaha asal yang tertinggal di usaha tujuan.
        foreach ($this->isi($b->id) as $t => $rows) {
            $this->assertStringNotContainsString($a->id, json_encode($rows), $t);
        }
        // Dipulihkan dua kali menghasilkan nomor yang sama, bukan data ganda.
        $id = $q->id;
        $this->pulihkan($file)->assertOk();
        $this->assertSame($id, Product::where('name', $p->name)->sole()->id);
    }

    public function test_ditolak_tanpa_mengubah_apa_pun(): void
    {
        $this->ramai();
        $a = Ctx::business();
        $file = $this->dump();
        $dulu = $this->isi($a->id);
        $lainUser = AuthController::build(['business' => 'Lain', 'name' => 'B', 'email' => 'b@uji.test', 'password' => 'rahasia123', 'pin' => '739164', 'settings' => []], false);
        $produkLain = Product::create(['name' => 'Rahasia lain', 'price' => 1])->id;
        Ctx::set($a);
        $this->pulihkan($file, ['password' => 'salah'])->assertStatus(422);
        $this->pulihkan($file, ['name' => 'Bukan'])->assertStatus(422);
        $this->pulihkan(substr($file, 0, (int) (strlen($file) * 0.8)))->assertStatus(422);
        $this->pulihkan('{"aplikasi":"Lain"}')->assertStatus(422);
        // Baris yang mengaku memakai nomor milik usaha lain
        $punya = Product::first()->id;
        $this->pulihkan(str_replace($punya, $produkLain, $file))->assertStatus(422);
        // Penunjuk ke data usaha lain
        $this->pulihkan(preg_replace('/("product_id":")[0-9a-f\-]{36}/', '${1}'.$produkLain, $file))->assertStatus(422);
        // Pembukuan yang diubah
        $this->pulihkan(preg_replace('/"debit":27000/', '"debit":26000', $file))->assertStatus(422);
        $this->assertEquals($dulu, $this->isi($a->id));
        $this->assertSame('Rahasia lain', DB::table('products')->where('id', $produkLain)->value('name'));
        foreach ([$this->manager, $this->cashier] as $u) {
            $this->as($u)->post('/api/restore', ['file' => $this->berkas($file), 'password' => 'x', 'name' => 'Uji'], ['Accept' => 'application/json'])->assertStatus(403);
        }
    }
}
