<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * On a live server the front server says who the visitor is, in a word of its own that no header can become
 * (see server/Caddyfile). PHP reads "X_Forwarded.For" as X-Forwarded-For, so the header alone could be forged.
 */
final class KnowVisitor
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $visitor = $request->server('VISITOR_IP');
        if (is_string($visitor) && filter_var($visitor, FILTER_VALIDATE_IP) !== false) {
            $request->headers->set('X-Forwarded-For', $visitor);
            $request->headers->set('X-Forwarded-Proto', 'https');
        }

        return $next($request);
    }
}
