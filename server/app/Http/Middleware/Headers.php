<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class Headers
{
    public function handle(Request $r, Closure $next)
    {
        $res = $next($r);
        $res->headers->set('X-Content-Type-Options', 'nosniff');
        $res->headers->set('X-Frame-Options', 'SAMEORIGIN');
        $res->headers->set('Referrer-Policy', 'same-origin');
        $res->headers->set('Permissions-Policy', 'camera=(self), geolocation=(self), bluetooth=(self), usb=(self), serial=(self)');
        if ($r->is('api/*')) {
            $res->headers->set('Cache-Control', 'no-store');
        }

        return $res;
    }
}
