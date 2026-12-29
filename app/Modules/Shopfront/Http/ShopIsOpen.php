<?php

namespace App\Modules\Shopfront\Http;

use App\Modules\Shopfront\Preview;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Until the owner opens the shop, buyers see one quiet page. The owner's preview passes. */
final class ShopIsOpen
{
    public function handle(Request $request, Closure $next): Response
    {
        $shop = $request->attributes->get('shop');

        if ($shop->status === 'live' || Preview::look($request, $shop) !== null) {
            return $next($request);
        }

        return response()->view('shopfront.soon', ['shop' => $shop], $request->path() === '/' ? 200 : 404)
            ->header('X-Robots-Tag', 'noindex');
    }
}
