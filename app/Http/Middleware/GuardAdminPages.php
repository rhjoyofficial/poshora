<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * No other site may show an admin page inside its own page. That includes our
 * shops: a seller decides what stands there, and to a browser a shop on our
 * free address and the admin site are the same site.
 */
final class GuardAdminPages
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        // Text of strangers stands on these pages: names, notes, messages. If one ever got in as a script, it would not run.
        // wasm: reading a bar code. blob: cutting a video. The development server of the scripts has its own ways.
        $scripts = Vite::isRunningHot() ? '' : "; script-src 'self' 'wasm-unsafe-eval'; worker-src 'self' blob:";
        $response->headers->set('Content-Security-Policy', "frame-ancestors 'none'; base-uri 'self'; object-src 'none'; form-action 'self'$scripts");
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');

        return $response;
    }
}
