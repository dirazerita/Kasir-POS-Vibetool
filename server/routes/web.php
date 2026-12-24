<?php

use App\Http\Controllers as C;
use App\Http\Middleware\PosAuth;
use App\Http\Middleware\Tx;
use Illuminate\Support\Facades\Route;

Route::prefix('api')->group(function () {
    Route::middleware('throttle:masuk')->group(function () {
        Route::post('auth/register', [C\AuthController::class, 'register']);
        Route::post('auth/demo', [C\AuthController::class, 'demo']);
        Route::post('auth/login', [C\AuthController::class, 'login']);
        Route::post('auth/activate', [C\AuthController::class, 'activate']);
    });
    Route::post('auth/pin', [C\AuthController::class, 'pin'])->middleware([PosAuth::class.':device', 'throttle:pin']);

    Route::middleware([PosAuth::class.':device', 'throttle:pos'])->group(function () {
        Route::post('sync/push', [C\SyncController::class, 'push']);
        Route::post('sync/pull', [C\SyncController::class, 'pull']);
        Route::post('check', [C\SyncController::class, 'check'])->middleware('throttle:pin');
        Route::get('kios', [C\PublicController::class, 'kiosk']);
        Route::post('kios', [C\PublicController::class, 'kioskOrder']);
        Route::post('payments/intents', [C\PaymentController::class, 'create']);
        Route::get('payments/recent', [C\PaymentController::class, 'recent']);
        Route::post('device/lan', [C\SyncController::class, 'lan']);
        Route::get('payments/intents/{id}', [C\PaymentController::class, 'show']);
        Route::post('payments/intents/{id}/simulate', [C\PaymentController::class, 'simulate']);
        Route::post('ppob/cek', [C\LinkController::class, 'ppobInquiry'])->middleware('throttle:pin');
        Route::post('ppob/jalan/{order}', [C\LinkController::class, 'ppobRun']);
    });

    // Memanggil penyedia luar, jadi tidak menahan transaksi database selama menunggu jawabannya
    Route::middleware([PosAuth::class.':user', 'throttle:pos'])->controller(C\LinkController::class)->group(function () {
        Route::get('ppob/produk', 'ppobProducts');
        Route::get('ppob', 'ppobList');
        Route::get('orders/{order}/kiriman', 'shipments');
        Route::post('orders/{order}/ongkir', 'shipRates');
        Route::post('orders/{order}/kiriman', 'ship');
        Route::post('kiriman/{id}/batal', 'shipCancel');
        Route::get('promosi/template', 'templates');
        Route::post('promosi/penerima', 'audience');
        Route::get('promosi', 'broadcasts');
        Route::post('promosi', 'broadcast');
        Route::get('promosi/{id}', 'broadcastItems');
        Route::post('promosi/{id}/{act}', 'broadcastAct');
        Route::get('chat', 'chats');
        Route::post('chat/uji', 'chatTry');
        Route::get('chat/{id}', 'chat');
        Route::post('chat/{id}', 'chatSend');
        Route::post('chat/{id}/bot', 'chatBot');
        Route::post('ai/saran', 'insight');
        Route::post('sambungan/{what}/tes', 'test');
    });

    Route::middleware([PosAuth::class.':user', 'throttle:pos', Tx::class])->group(function () {
        Route::get('me', [C\AuthController::class, 'whoami']);
        Route::post('auth/logout', [C\AuthController::class, 'logout']);
        Route::post('auth/set-pin', [C\AuthController::class, 'setPin'])->middleware('throttle:pin');
        Route::post('auth/set-password', [C\AuthController::class, 'setPassword'])->middleware('throttle:pin');
        Route::post('devices', [C\AuthController::class, 'registerDevice']);
        Route::post('devices/invite', [C\AuthController::class, 'invite']);
        Route::get('devices', [C\OfficeController::class, 'devices']);
        Route::put('devices/{id}', [C\OfficeController::class, 'updateDevice']);
        Route::delete('devices/{id}', [C\OfficeController::class, 'revokeDevice']);
        Route::get('sync/rejected', [C\OfficeController::class, 'rejectedOps']);

        Route::get('r/{name}', [C\ResourceController::class, 'index']);
        Route::post('r/{name}', [C\ResourceController::class, 'store']);
        Route::put('r/{name}/{id}', [C\ResourceController::class, 'update']);
        Route::delete('r/{name}/{id}', [C\ResourceController::class, 'destroy']);

        Route::post('upload', [C\OfficeController::class, 'upload']);
        Route::post('products/import', [C\OfficeController::class, 'import']);
        Route::post('products/reprice', [C\OfficeController::class, 'reprice']);
        Route::get('purchases', [C\OfficeController::class, 'purchases']);
        Route::post('purchases', [C\OfficeController::class, 'savePurchase']);
        Route::put('purchases/{id}', [C\OfficeController::class, 'savePurchase']);
        Route::post('purchases/{id}/{act}', [C\OfficeController::class, 'purchaseAction']);
        Route::get('stock-docs', [C\OfficeController::class, 'docs']);
        Route::post('stock-docs', [C\OfficeController::class, 'saveDoc']);
        Route::put('stock-docs/{id}', [C\OfficeController::class, 'saveDoc']);
        Route::post('stock-docs/{id}/process', [C\OfficeController::class, 'processDoc']);
        Route::post('stock-docs/{id}/cancel', [C\OfficeController::class, 'cancelDoc']);
        Route::get('stock-movements', [C\OfficeController::class, 'movements']);
        Route::get('serials', [C\OfficeController::class, 'serials']);

        Route::get('customers/{id}', [C\OfficeController::class, 'customer']);
        Route::post('customers/{id}/adjust', [C\OfficeController::class, 'adjustCustomer']);
        Route::post('customers/{id}/merge', [C\OfficeController::class, 'mergeCustomer']);
        Route::post('customers/{id}/forget', [C\OfficeController::class, 'forgetCustomer']);
        Route::get('gift-cards', [C\OfficeController::class, 'giftCards']);
        Route::post('gift-cards', [C\OfficeController::class, 'issueGiftCard']);
        Route::get('audience', [C\OfficeController::class, 'audience']);

        Route::post('settings', [C\OfficeController::class, 'settings']);
        Route::match(['get', 'post'], 'secrets', [C\OfficeController::class, 'secrets']);
        Route::get('api-keys', [C\OfficeController::class, 'apiKeys']);
        Route::post('api-keys', [C\OfficeController::class, 'createApiKey']);
        Route::delete('api-keys/{id}', [C\OfficeController::class, 'deleteApiKey']);
        Route::post('cost-method', [C\OfficeController::class, 'costMethod']);
        Route::get('restore/snapshots', [C\BackupController::class, 'snapshots']);
        Route::post('restore/check', [C\BackupController::class, 'check']);
        Route::post('restore', [C\BackupController::class, 'restore']);
        Route::get('backup', [C\BackupController::class, 'download']);

        Route::get('expenses', [C\MoneyController::class, 'expenses']);
        Route::post('expenses', [C\MoneyController::class, 'addExpense']);
        Route::delete('expenses/{id}', [C\MoneyController::class, 'deleteExpense']);
        Route::post('journals', [C\MoneyController::class, 'journal']);
        Route::get('bank', [C\MoneyController::class, 'bank']);
        Route::post('bank/import', [C\MoneyController::class, 'importBank']);
        Route::post('bank/{id}/match', [C\MoneyController::class, 'matchBank']);
        Route::get('attendance', [C\MoneyController::class, 'attendance']);
        Route::put('attendance/{id}', [C\MoneyController::class, 'fixAttendance']);
        Route::get('attendance/{id}/photo/{which}', [C\MoneyController::class, 'photo']);
        Route::get('pay-profiles', [C\MoneyController::class, 'payProfiles']);
        Route::put('pay-profiles/{id}', [C\MoneyController::class, 'savePayProfile']);
        Route::get('pay-rates', [C\MoneyController::class, 'rates']);
        Route::post('pay-rates', [C\MoneyController::class, 'saveRate']);
        Route::delete('pay-rates/{id}', [C\MoneyController::class, 'deleteRate']);
        Route::post('payroll', [C\MoneyController::class, 'payroll']);
        Route::put('payroll/{id}', [C\MoneyController::class, 'editPayroll']);
        Route::post('payroll/{id}/pay', [C\MoneyController::class, 'payPayroll']);
        Route::post('consignors/pay', [C\MoneyController::class, 'payConsignor']);

        Route::get('dashboard', [C\ReportController::class, 'dashboard']);
        Route::get('reports/{name}', [C\ReportController::class, 'show']);
        Route::get('forecast', [C\ReportController::class, 'forecast']);
        Route::get('audit', [C\ReportController::class, 'audit']);
        Route::get('orders', [C\ReportController::class, 'orders']);
    });

    // Halaman pelanggan
    Route::prefix('p')->middleware('throttle:publik')->group(function () {
        Route::get('toko/{slug}', [C\PublicController::class, 'shop']);
        Route::post('toko/{slug}/ongkir', [C\PublicController::class, 'shopRates'])->middleware('throttle:pesan');
        Route::get('berhenti/{token}', [C\LinkController::class, 'stopInfo']);
        Route::post('berhenti/{token}', [C\LinkController::class, 'stop']);
        Route::post('toko/{slug}', [C\PublicController::class, 'shopOrder'])->middleware('throttle:pesan');
        Route::get('meja/{token}', [C\PublicController::class, 'tableMenu']);
        Route::post('meja/{token}', [C\PublicController::class, 'tableOrder'])->middleware('throttle:pesan');
        Route::get('struk/{token}', [C\PublicController::class, 'receipt']);
        Route::post('struk/{token}/bayar', [C\PublicController::class, 'pay'])->middleware('throttle:pesan');
        Route::get('struk/{token}/bayar/{id}', [C\PublicController::class, 'payStatus']);
        Route::post('struk/{token}/ulasan', [C\PublicController::class, 'feedback'])->middleware('throttle:pesan');
        Route::get('janji/{slug}', [C\PublicController::class, 'bookingInfo']);
        Route::post('janji/{slug}', [C\PublicController::class, 'book'])->middleware('throttle:pesan');
    });

    Route::middleware('throttle:hook')->group(function () {
        Route::get('hook/meta/{business}', [C\LinkController::class, 'metaVerify']);
        Route::post('hook/meta/{business}', [C\LinkController::class, 'metaHook']);
        Route::post('hook/digiflazz/{business}', [C\LinkController::class, 'digiflazzHook']);
        Route::post('hook/biteship/{business}', [C\LinkController::class, 'biteshipHook']);
        Route::post('hook/{provider}/{business}', [C\PaymentController::class, 'hook']);
    });

    Route::prefix('v1')->middleware([PosAuth::class.':api', 'throttle:pos'])->group(function () {
        Route::get('outlets', [C\ApiController::class, 'outlets']);
        Route::get('products', [C\ApiController::class, 'products']);
        Route::get('stock', [C\ApiController::class, 'stock']);
        Route::get('orders', [C\ApiController::class, 'orders']);
        Route::post('orders', [C\ApiController::class, 'createOrder']);
        Route::get('customers', [C\ApiController::class, 'customers']);
    });

    Route::any('{any}', fn () => response()->json(['message' => 'Alamat tidak dikenal.'], 404))->where('any', '.*');
});

Route::get('gambar/{path}', function (string $path) {
    abort_unless(preg_match('#^[A-Za-z0-9\-]+/[A-Za-z0-9]+\.jpg$#', $path) && Storage::disk('local')->exists("gambar/$path"), 404);

    return response(Storage::disk('local')->get("gambar/$path"), 200, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'public, max-age=31536000, immutable']);
})->where('path', '.*');

Route::get('toko/{slug}/katalog.csv', [C\LinkController::class, 'feed'])->middleware('throttle:publik');

// Dilayani dari akar situs supaya berlaku untuk seluruh halaman
Route::get('sw.js', fn () => is_file(public_path('app/sw.js')) ? response(file_get_contents(public_path('app/sw.js')), 200, ['Content-Type' => 'text/javascript', 'Cache-Control' => 'no-cache']) : abort(404));

// Aplikasi web (hasil build web/ disalin ke public/app)
Route::get('{any?}', function () {
    $f = public_path('app/index.html');

    return is_file($f) ? response(file_get_contents($f), 200, ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-cache']) : response('Aplikasi web belum dibangun. Jalankan "npm run build" di folder web.', 503);
})->where('any', '.*');
