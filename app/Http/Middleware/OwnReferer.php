<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * "Go back" uses the Referer header. One from another site is dropped, so no
 * answer of ours, also not an error, can send a person there.
 */
final class OwnReferer
{
    public function handle(Request $request, Closure $next): Response
    {
        $from = $request->headers->get('referer');

        if ($from !== null && parse_url($from, PHP_URL_HOST) !== $request->getHost()) {
            $request->headers->remove('referer');
        }

        return $next($request);
    }
}
