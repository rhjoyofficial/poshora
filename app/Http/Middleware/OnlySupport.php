<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/** Our own people. For everybody else these pages do not exist. */
final class OnlySupport
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(DB::scalar('select is_support()') === true, 404);

        return $next($request);
    }
}
