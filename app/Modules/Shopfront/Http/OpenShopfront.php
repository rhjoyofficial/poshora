<?php

namespace App\Modules\Shopfront\Http;

use App\Modules\Domains\Models\Domain;
use App\Modules\Shops\Models\Shop;
use App\Support\Hosts;
use App\Support\Tenancy\Tenant;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/** Finds the shop from the name in the address bar and opens it for a buyer. */
final class OpenShopfront
{
    /** What stays of a closed shop until it is deleted: whoever ordered, or was just paying, still sees the order. */
    private const STAYS = ['o/{token}', 'pay/{invoice}', 'language'];

    public function __construct(private readonly Tenant $tenant) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->tenant->forget();

        $name = rtrim(strtolower($request->getHost()), '.');
        [$shop, $main] = $this->find($name);
        abort_if($shop === null || ($shop->status === 'closed' && ! in_array($request->route()?->uri(), self::STAYS, true)), 404);

        // Compared as it was typed: the same name with a dot at the end is a second address.
        if ($request->getHost() !== $main) {
            // One hour and only in the browser, so nobody is sent for long to a
            // domain that was removed.
            return redirect()->away(Hosts::url($main, $request->getRequestUri()), 301)
                ->header('Cache-Control', 'private, max-age=3600');
        }

        $request->attributes->set('shop', $shop);
        // The name has done its work. Left here, a page would get it in place of its own id.
        $request->route()?->forgetParameter('host');

        return $next($request);
    }

    /** @return array{Shop|null, string} the shop and the name it should be seen on */
    private function find(string $name): array
    {
        $ending = '.'.config('poshora.shop_domain');

        if (str_ends_with($name, $ending)) {
            $shop = Shop::query()->whereNull('forgotten_at')->where('slug', substr($name, 0, -strlen($ending)))->first();
            $this->tenant->enter($shop);

            $own = $shop === null ? null : Domain::query()->where('state', 'live')->first();

            // Nobody is sent to a domain that shows a warning or goes elsewhere just now.
            return [$shop, $own !== null && ($own->found['certificate'] ?? false) ? $own->host : $name];
        }

        $row = DB::selectOne('select * from shop_for_host(?)', [$name]);

        if ($row === null) {
            return [null, $name];
        }

        $shop = Shop::query()->whereKey($row->shop_id)->first();
        $this->tenant->enter($shop);

        return [$shop, (string) $row->host];
    }
}
