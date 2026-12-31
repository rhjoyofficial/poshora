<?php

namespace App\Http\Middleware;

use App\Modules\Accounts\Models\User;
use App\Modules\Help\LookIn;
use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use App\Support\Tenancy\Tenant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Opens the shop named in the address, but only for its own people, and for us while its owner lets us look. */
final class EnterShop
{
    public function __construct(private readonly Tenant $tenant, private readonly LookIn $lookIn) {}

    public function handle(Request $request, Closure $next): Response
    {
        $shop = $request->route('shop');
        abort_unless($shop instanceof Shop, 404);

        $this->tenant->enter($shop);

        $member = Member::query()
            ->with('adjustments')
            ->where('user_id', $request->user()?->getAuthIdentifier())
            ->where('status', 'active')
            ->first();

        $user = $request->user();
        if ($member === null && $user instanceof User && ($look = $this->lookIn->allowed($user, $shop)) !== null) {
            return $this->lookIn->pass($request, $shop, $user, $look, $next);
        }

        if ($member === null) {
            $this->tenant->enter(null);
            // The same answer as for a shop that does not exist.
            abort(404);
        }

        $request->attributes->set('shop', $shop);
        $request->attributes->set('member', $member);

        // Of a closed shop there is one page, and the ways out of it.
        if ($shop->status === 'closed' && ! $request->routeIs('closed', 'data.ask', 'data.take', 'shop.reopen', 'plan.bill')) {
            return redirect()->route('closed', $shop, $request->isMethod('GET') ? 302 : 303);
        }

        return $next($request);
    }
}
