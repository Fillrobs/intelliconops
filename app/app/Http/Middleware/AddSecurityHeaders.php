<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class AddSecurityHeaders
{
    public function handle(Request $request, Closure $next): mixed
    {
        $response = $next($request);

        $response->headers->set('Content-Security-Policy',
            "default-src 'self'; ".
            "script-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net; ".
            "style-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net; ".
            "img-src 'self' data: https://cdn.jsdelivr.net; ".
            "font-src 'self' https://cdn.jsdelivr.net; ".
            "connect-src 'self' https://cdn.jsdelivr.net; ".
            "frame-ancestors 'none'; ".
            "base-uri 'self'; ".
            "form-action 'self';"
        );

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');

        return $response;
    }
}
