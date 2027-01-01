<?php

namespace App\Http\Middleware;

use App\Modules\Payments\Http\PhoneDoorController;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** A door for strangers reads no more than what belongs there. Before anything else looks at every word of it. */
final class SmallBodies
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        abort_if($request->is('hooks/pay-phone', 'hooks/pay-phone/*') && strlen((string) $request->getContent()) > PhoneDoorController::MOST_BYTES, 413);

        return $next($request);
    }
}
