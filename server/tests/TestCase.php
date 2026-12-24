<?php

namespace Tests;

use App\Http\Controllers\AuthController;
use App\Models\Customer;
use App\Models\Device;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\Role;
use App\Models\Stock;
use App\Models\User;
use App\Services\Cart;
use App\Support\Ctx;
use App\Support\Pin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as Base;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Perlengkapan uji: satu usaha dengan pemilik, manajer, kasir, dan satu perangkat. */
abstract class TestCase extends Base
{
    use RefreshDatabase;

    protected User $owner;

    protected User $cashier;

    protected User $manager;

    protected Outlet $outlet;

    protected Device $device;

    protected string $deviceToken = 'dev-token';

    protected ?string $shiftId = null;

    protected function boot(array $settings = [], bool $demo = false): void
    {
        \App\Services\Books::flush();
        $this->owner = AuthController::build(['business' => 'Uji', 'name' => 'Pemilik', 'email' => Str::random(6).'@uji.test', 'password' => 'rahasia123', 'pin' => '482915', 'settings' => $settings], $demo);
        $this->outlet = Outlet::first();
        $this->cashier = $this->staff('Kasir', 'Kasir');
        $this->manager = $this->staff('Manajer', 'Manajer');
        [$this->device, $this->deviceToken] = $this->device();
    }

    protected function staff(string $name, string $role): User
    {
        $u = new User(['name' => $name, 'role_id' => Role::where('name', $role)->value('id')]);
        $u->setPin('739164');
        $u->save();

        return $u->load('role');
    }

    protected function device(?Outlet $o = null): array
    {
        $d = Device::create(['outlet_id' => ($o ?? $this->outlet)->id, 'name' => 'Tes', 'code' => 'T'.random_int(1, 99999)]);
        $t = Str::random(20);
        DB::table('tokens')->insert(['business_id' => Ctx::id(), 'kind' => 'device', 'hash' => hash('sha256', $t), 'device_id' => $d->id]);

        return [$d, $t];
    }

    protected function userToken(User $u): string
    {
        $t = Str::random(20);
        DB::table('tokens')->insert(['business_id' => $u->business_id, 'kind' => 'user', 'hash' => hash('sha256', $t), 'user_id' => $u->id]);

        return $t;
    }

    protected function as(User $u): static
    {
        return $this->withToken($this->userToken($u));
    }

    protected function product(array $f = [], int $stock = 0, int $cost = 0): Product
    {
        $p = Product::create($f + ['name' => 'Barang '.Str::random(4), 'price' => 10000, 'cost' => $cost]);
        if ($stock) {
            \App\Services\StockService::move($this->outlet->id, $p, $stock * 1000, 'awal', 'awal|'.$p->id, ['unit_cost' => $cost]);
            \App\Services\Books::post('awal|'.$p->id, '2026-01-01', 'awal', ['1104' => $stock * $cost, '3101' => -$stock * $cost]);
        }

        return $p->refresh();
    }

    protected function qty(Product $p, ?Outlet $o = null): int
    {
        return (int) Stock::where('outlet_id', ($o ?? $this->outlet)->id)->where('product_id', $p->id)->value('qty_m');
    }

    protected function op(string $type, array $payload, ?User $u = null, ?string $id = null): array
    {
        $u ??= $this->cashier;
        $id ??= (string) Str::uuid7();
        $body = json_encode($payload);

        return ['id' => $id, 'type' => $type, 'user_id' => $u->id, 'payload' => $body, 'proof' => Pin::sign($u->pin_key, "op|$id|$type|".hash('sha256', $body))];
    }

    protected function push(array ...$ops): array
    {
        $b = Ctx::business();
        $r = $this->withToken($this->deviceToken)->postJson('/api/sync/push', ['ops' => $ops])->assertOk()->json('results');
        Ctx::set($b->refresh());

        return $r;
    }

    protected function ok(array $op): array
    {
        $r = $this->push($op)[0];
        $this->assertSame('ok', $r['status'], json_encode($r));

        return $r['result'];
    }

    protected function rejected(array $op, string $why = ''): void
    {
        $r = $this->push($op)[0];
        $this->assertSame('ditolak', $r['status'], json_encode($r));
        $why && $this->assertStringContainsString($why, $r['error']);
    }

    protected function approve(User $u, string $action, string $subject, string $detail = ''): array
    {
        return ['user_id' => $u->id, 'action' => $action, 'proof' => Pin::sign($u->pin_key, "setuju|$action|$subject|$detail")];
    }

    protected function openShift(int $cash = 100000): string
    {
        $this->ok($this->op('shift.open', ['id' => $this->shiftId = (string) Str::uuid7(), 'outlet_id' => $this->outlet->id, 'opening_cash' => $cash]));

        return $this->shiftId;
    }

    /** @param array<int,array{0:Product,1:int|float,2?:array}> $items */
    protected function sale(array $items, array $o = [], string $method = 'tunai'): array
    {
        $lines = [];
        foreach ($items as $i => $x) {
            $lines[] = ($x[2] ?? []) + ['id' => (string) Str::uuid7(), 'product_id' => $x[0]->id, 'name' => $x[0]->name, 'qty_m' => (int) ($x[1] * 1000), 'price' => $x[0]->price, 'line_rev' => 1, 'sort' => $i];
        }
        $d = $o + ['id' => (string) Str::uuid7(), 'no' => 'T-'.Str::random(8), 'outlet_id' => $this->outlet->id, 'shift_id' => $this->shiftId, 'lines' => $lines, 'cfg' => []];
        $c = Cart::calc(['lines' => $d['lines'], 'cfg' => $d['cfg'], 'discount' => $d['discount'] ?? null, 'voucher_amount' => $d['voucher_amount'] ?? 0, 'points_amount' => ($d['points_used'] ?? 0) * 100, 'delivery_fee' => $d['delivery_fee'] ?? 0, 'tip' => $d['tip'] ?? 0, 'cash_rounding' => $method === 'tunai']);
        $d['totals'] ??= ['total' => $c['total'], 'rounding' => $c['rounding']];
        $d['payments'] ??= $c['total'] > 0 ? [['id' => (string) Str::uuid7(), 'method' => $method, 'amount' => $c['total']]] : [];

        return $d;
    }

    protected function balance(string $code): int
    {
        return (int) DB::table('journal_lines')->join('accounts', 'accounts.id', '=', 'account_id')->where('accounts.business_id', Ctx::id())->where('code', $code)->sum(DB::raw('debit - credit'));
    }

    /** Buku besar seimbang dan nilai persediaan sama dengan jumlah semua mutasi. */
    protected function assertBooks(): void
    {
        $this->assertSame(0, (int) DB::table('journal_lines')->sum(DB::raw('debit - credit')));
        $this->assertSame((int) DB::table('stock_movements')->where('business_id', Ctx::id())->sum('value'), $this->balance('1104'), 'persediaan di buku besar = mutasi stok');
        foreach (DB::table('stocks')->get() as $s) {
            $this->assertSame((int) $s->qty_m, (int) DB::table('stock_movements')->where('outlet_id', $s->outlet_id)->where('product_id', $s->product_id)->sum('qty_m'));
        }
    }
}
