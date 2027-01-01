<?php

namespace App\Modules\Shopfront\Http;

use App\Modules\Shopfront\Models\ShopFront;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Goods, basket and checkout are not there on a site that sells nothing, also when somebody types the address. */
final class SellsHere
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(ShopFront::mine()->sells, 404);

        return $next($request);
    }
}
