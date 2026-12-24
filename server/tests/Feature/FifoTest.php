<?php

namespace Tests\Feature;

use App\Models\OrderItem;
use App\Models\StockLayer;
use App\Services\CostMethod;
use App\Services\Reports;
use App\Services\StockService;
use App\Support\Ctx;
use App\Support\Settings;
use Tests\TestCase;

class FifoTest extends TestCase
{
    private function buy($p, int $qty, int $cost, string $at): void
    {
        StockService::move($this->outlet->id, $p, $qty * 1000, 'beli', "uji|{$p->id}|$at", ['unit_cost' => $cost, 'at' => $at]);
        \App\Services\Books::post("uji|{$p->id}|$at", substr($at, 0, 10), 'beli', ['1104' => $qty * $cost, '1101' => -$qty * $cost]);
    }

    private function lapisan($p): array
    {
        return StockLayer::where('product_id', $p->id)->orderBy('received_at')->get()->map(fn ($l) => [$l->qty_m, $l->unit_cost])->all();
    }

    public function test_barang_pertama_masuk_keluar_dulu(): void
    {
        $this->boot();
        CostMethod::switch('fifo');
        $this->openShift();
        $p = $this->product(['price' => 5000]);
        $this->buy($p, 10, 1000, '2026-12-01 01:00:00');
        $this->buy($p, 10, 2000, '2026-12-02 01:00:00');
        $s = $this->ok($this->op('sale.create', $this->sale([[$p, 12]])));
        $this->assertSame(10 * 1000 + 2 * 2000, (int) OrderItem::where('order_id', $s['id'])->value('cogs'));
        $this->assertSame([[8000, 2000]], $this->lapisan($p));
        $this->assertBooks();
        // Jual melebihi stok, lalu barang datang: yang menutup minus tidak menjadi lapisan.
        $this->ok($this->op('sale.create', $this->sale([[$p, 10]])));
        $this->assertSame([], $this->lapisan($p));
        $this->buy($p, 5, 3000, '2026-12-03 01:00:00');
        $this->assertSame([[3000, 3000]], $this->lapisan($p));
        $this->assertSame(3000, $this->qty($p));
        $this->assertBooks();
    }

    public function test_ganti_cara_tidak_mengubah_laporan_lama(): void
    {
        $this->boot();
        $this->openShift();
        $p = $this->product(['price' => 5000]);
        $this->buy($p, 10, 1000, '2026-12-01 01:00:00');
        $this->buy($p, 10, 2000, '2026-12-02 01:00:00');
        $this->ok($this->op('sale.create', $this->sale([[$p, 4]])));
        $f = ['from' => Settings::today(), 'to' => Settings::today(), 'outlets' => [$this->outlet->id]];
        $foto = fn () => [Reports::laba_rugi($f), OrderItem::orderBy('id')->pluck('cogs')->all(), $this->balance('1104'), $this->balance('5101')];
        $lama = $foto();
        $this->assertSame([6000], $lama[1]);
        // Tidak bisa diselundupkan lewat simpan pengaturan biasa.
        $b = Ctx::business();
        $this->as($this->owner)->postJson('/api/settings', ['settings' => ['cost_method' => 'fifo']])->assertOk();
        Ctx::set($b->refresh());
        $this->assertSame('rata', Settings::for()['cost_method']);
        $this->as($this->cashier)->postJson('/api/cost-method', ['method' => 'fifo'])->assertStatus(403);
        $this->as($this->owner)->postJson('/api/cost-method', ['method' => 'fifo'])->assertOk()->assertJsonPath('cost_method', 'fifo');
        Ctx::set($b->refresh());
        $this->assertEquals($lama, $foto());
        $this->assertSame([[16000, 1500]], $this->lapisan($p));
        $this->buy($p, 10, 4000, '2027-01-01 01:00:00');
        $this->ok($this->op('sale.create', $this->sale([[$p, 17]])));
        $this->assertSame(6000 + 16 * 1500 + 4000, (int) OrderItem::sum('cogs'));
        $this->assertBooks();
        // Menyimpan pengaturan lain tidak mengembalikan cara hitung.
        $this->as($this->owner)->postJson('/api/settings', ['settings' => ['tax_bp' => 0]]);
        Ctx::set($b->refresh());
        $this->assertSame('fifo', Settings::for()['cost_method']);
        CostMethod::switch('rata');
        $this->assertSame(0, StockLayer::count());
        $this->assertBooks();
    }
}
