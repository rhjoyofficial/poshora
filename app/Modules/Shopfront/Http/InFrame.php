<?php

namespace App\Modules\Shopfront\Http;

use App\Modules\Shopfront\Preview;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** A draft beside the tools of the seller. Whoever has no pass for it finds nothing here. */
final class InFrame
{
    public function handle(Request $request, Closure $next): Response
    {
        $shows = Preview::read($request->attributes->get('shop'), $request->route('pass'), Preview::FRAME) ?? abort(404);
        $request->attributes->set(Preview::FRAME, $shows);
        $request->route()?->forgetParameter('pass');

        return $next($request);
    }
}
