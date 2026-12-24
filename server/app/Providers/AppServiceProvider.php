<?php

namespace App\Providers;

use App\Support\Ctx;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if (str_starts_with((string) config('app.url'), 'https://')) {
            URL::forceScheme('https');
        }
        $who = fn (Request $r) => $r->bearerToken() ? sha1($r->bearerToken()) : $r->ip();
        \Illuminate\Database\Connection::resolverFor('sqlite', fn (...$a) => new \App\Database\SqliteConnection(...$a));
        $k = max(1, (int) config('pos.limit_factor')); // hanya dinaikkan untuk uji otomatis
        RateLimiter::for('masuk', fn (Request $r) => [Limit::perMinute($k * 10)->by($r->ip()), Limit::perMinute($k * 6)->by('e'.strtolower((string) $r->input('email', $r->ip())))]);
        RateLimiter::for('pin', fn (Request $r) => Limit::perMinute(20)->by($who($r)));
        RateLimiter::for('pos', fn (Request $r) => Limit::perMinute(600)->by($who($r)));
        RateLimiter::for('publik', fn (Request $r) => Limit::perMinute(120)->by($r->ip()));
        RateLimiter::for('hook', fn (Request $r) => Limit::perMinute(3000)->by('h'.$r->ip()));
        RateLimiter::for('pesan', fn (Request $r) => Limit::perMinute($k * 12)->by($r->ip()));
    }
}
