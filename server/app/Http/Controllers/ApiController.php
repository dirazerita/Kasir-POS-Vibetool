<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\Stock;
use App\Services\PublicService;
use App\Support\Ctx;
use App\Support\Fail;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** API terbuka untuk sambungan sendiri. Lihat docs/API.md. */
class ApiController
{
    private static function need(string $s): void
    {
        in_array($s, Ctx::$apiScopes ?? [], true) || throw new Fail('Kunci API ini tidak punya izin '.$s.'.', 403);
    }

    private static function page($q, Request $r): array
    {
        $n = min(200, max(1, (int) $r->query('limit', 50)));
        $p = $q->paginate($n);

        return ['data' => $p->items(), 'page' => $p->currentPage(), 'pages' => $p->lastPage(), 'total' => $p->total()];
    }

    public function outlets()
    {
        self::need('baca');

        return ['data' => Outlet::get(['id', 'name', 'code', 'type', 'address', 'phone', 'active'])];
    }

    public function products(Request $r)
    {
        self::need('baca');

        return self::page(Product::orderBy('name')->when($r->filled('sku'), fn ($q) => $q->where('sku', $r->query('sku')))->when($r->filled('barcode'), fn ($q) => $q->where('barcode', $r->query('barcode')))->select(['id', 'parent_id', 'name', 'variant_name', 'sku', 'barcode', 'type', 'price', 'unit', 'category_id', 'track_stock', 'active', 'updated_at']), $r);
    }

    public function stock(Request $r)
    {
        self::need('baca');

        return self::page(Stock::orderBy('product_id')->when($r->filled('outlet_id'), fn ($q) => $q->where('outlet_id', $r->query('outlet_id')))->when($r->filled('product_id'), fn ($q) => $q->where('product_id', $r->query('product_id')))->select(['outlet_id', 'product_id', 'qty_m', 'updated_at']), $r);
    }

    public function orders(Request $r)
    {
        self::need('baca');
        $q = Order::with('items', 'payments')->orderByDesc('opened_at')->when($r->filled('status'), fn ($q) => $q->where('status', $r->query('status')))->when($r->filled('from'), fn ($q) => $q->where('business_date', '>=', substr($r->query('from'), 0, 10)))->when($r->filled('to'), fn ($q) => $q->where('business_date', '<=', substr($r->query('to'), 0, 10)));

        return self::page($q, $r);
    }

    public function customers(Request $r)
    {
        self::need('baca');

        return self::page(Customer::orderBy('name')->select(['id', 'name', 'phone', 'points', 'total_spend', 'visits', 'updated_at']), $r);
    }

    public function createOrder(Request $r)
    {
        self::need('tulis');
        $d = $r->validate(['outlet_id' => 'required|uuid', 'channel' => 'nullable|string|max:20', 'items' => 'required|array|min:1', 'name' => 'nullable|string|max:60', 'phone' => 'nullable|string|max:30', 'address' => 'nullable|string|max:300', 'note' => 'nullable|string|max:300']);
        $o = Outlet::find($d['outlet_id']) ?? throw new Fail('Outlet tidak ditemukan.');
        $or = DB::transaction(fn () => PublicService::order($o, $d['channel'] ?? 'online', $d));

        return response()->json(['id' => $or->id, 'no' => $or->no, 'total' => $or->total, 'token' => $or->token], 201);
    }
}
