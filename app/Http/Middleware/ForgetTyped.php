<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** The pages keep what was typed by themselves. A copy of it in the visit would only take room, up to a whole form of it. */
final class ForgetTyped
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $request->hasSession() && $request->session()->forget('_old_input');

        return $response;
    }
}
