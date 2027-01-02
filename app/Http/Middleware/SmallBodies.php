<?php

namespace App\Http\Middleware;

use App\Modules\Payments\Http\PhoneDoorController;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** A door for strangers reads no more than what belongs there. Before anything else looks at every word of it, or writes it down. */
final class SmallBodies
{
    /** No page of ours has a longer address. The last one is kept with the visit. */
    private const LONGEST_ADDRESS = 4000;

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        abort_if(strlen($request->getRequestUri()) > self::LONGEST_ADDRESS, 414);
        abort_if($request->is('hooks/pay-phone', 'hooks/pay-phone/*') && strlen((string) $request->getContent()) > PhoneDoorController::MOST_BYTES, 413);

        return $next($request);
    }
}
