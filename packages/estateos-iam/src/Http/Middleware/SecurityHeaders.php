<?php

namespace EstateOS\IAM\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/** CSP, framing, sniffing and referrer protections. Relaxed only while the Vite dev server is running. */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);
        $hot = is_file(public_path('hot'));
        $dev = $hot ? ' '.trim((string) @file_get_contents(public_path('hot'))).' ws: wss:' : '';
        $csp = "default-src 'self'; script-src 'self'".($hot ? " 'unsafe-inline'".$dev : '')
            ."; style-src 'self' 'unsafe-inline'".$dev
            ."; img-src 'self' data:; font-src 'self' data:; connect-src 'self'".$dev
            ."; frame-ancestors 'none'; base-uri 'self'; form-action 'self'; object-src 'none'";

        $response->headers->set('Content-Security-Policy', $csp);
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        if ($request->isSecure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }
        if ($request->user()) {
            $response->headers->set('Cache-Control', 'no-store, private');
        }

        return $response;
    }
}
