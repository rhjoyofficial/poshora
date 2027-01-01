<?php

namespace App\Modules\Woo\Http;

use App\Http\Controllers\Controller;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use App\Modules\Woo\Actions\LeaveWoo;
use App\Modules\Woo\Jobs\CheckWoo;
use App\Modules\Woo\Models\WooShop;
use App\Support\Tenancy\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Where a person comes back to after saying yes in the WooCommerce shop. Somebody could have sent
 * that page to the owner of another shop, to get the keys of it. So the keys are used only when the
 * owner of this shop comes back, and anybody else who comes back ends it, also for a while after.
 *
 * It stops the page as we made it from being passed on. Who changes the addresses in that page can
 * also have the keys sent to a place of their own, without us, so more than this cannot be checked here.
 */
final class WooBackController extends Controller
{
    private const WATCHED_MINUTES = 60;

    public function __invoke(Request $request, string $word, Tenant $tenant, LeaveWoo $leave): RedirectResponse|Response
    {
        $id = DB::scalar('select woo_back(?)', [hash('sha256', $word)]);
        $shop = is_numeric($id) ? Shop::query()->whereKey((int) $id)->first() : null;
        abort_if($shop === null, 404);

        $isOwner = $tenant->run($shop, function () use ($request, $leave): bool {
            $who = $request->user()?->getAuthIdentifier();
            if ($who === null || ! Member::query()->where('user_id', $who)->where('status', 'active')->where('role', Role::Owner)->exists()) {
                $leave(stranger: true);

                return false;
            }
            $woo = WooShop::query()->firstOrFail();
            if (WooShop::query()->whereKey($woo->id)->where('state', 'came')->update(['state' => 'checks', 'back_until' => now()->addMinutes(self::WATCHED_MINUTES)]) === 1) {
                CheckWoo::dispatch($woo->shop_id, $woo->id);
            }

            return true;
        });

        return $isOwner ? redirect("/s/$shop->slug/woo") : Inertia::render('problem', ['status' => 'stranger']);
    }
}
