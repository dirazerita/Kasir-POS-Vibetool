<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(web: __DIR__.'/../routes/web.php', commands: __DIR__.'/../routes/console.php', health: '/up')
    ->withMiddleware(function (Middleware $m): void {
        // API memakai token di header, bukan cookie: sesi dan CSRF tidak dipakai.
        $m->group('web', [\Illuminate\Routing\Middleware\SubstituteBindings::class]);
        $m->append(\App\Http\Middleware\Headers::class);
    })
    ->withExceptions(function (Exceptions $e): void {
        $e->shouldRenderJsonWhen(fn (Request $r) => $r->is('api/*'));
        $e->render(function (\Illuminate\Validation\ValidationException $x, Request $r) {
            return $r->is('api/*') ? response()->json(['message' => collect($x->errors())->flatten()->first(), 'errors' => $x->errors()], 422) : null;
        });
        $e->render(function (\Symfony\Component\HttpKernel\Exception\NotFoundHttpException $x, Request $r) {
            return $r->is('api/*') ? response()->json(['message' => 'Data tidak ditemukan.'], 404) : null;
        });
        $e->render(function (\Illuminate\Http\Exceptions\ThrottleRequestsException $x, Request $r) {
            return $r->is('api/*') ? response()->json(['message' => 'Terlalu banyak percobaan. Tunggu sebentar lalu coba lagi.'], 429, $x->getHeaders()) : null;
        });
    })->create();
