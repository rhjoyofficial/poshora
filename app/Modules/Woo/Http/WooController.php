<?php

namespace App\Modules\Woo\Http;

use App\Http\Controllers\Controller;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use App\Modules\Woo\Actions\JoinWoo;
use App\Modules\Woo\Actions\LeaveWoo;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/** Joins the seller's WooCommerce shop. Only the owner, because it gives us the keys of that shop. */
final class WooController extends Controller
{
    public function join(Request $request, Shop $shop, JoinWoo $join): Response
    {
        $this->ownerOnly($request);
        $typed = $request->validate(['address' => ['required', 'string', 'max:300']])['address'];
        $address = JoinWoo::address($typed) ?? throw ValidationException::withMessages(['address' => __('woo.no_address')]);
        $to = $join($shop, $address) ?? throw ValidationException::withMessages(['address' => __('woo.joined_already')]);

        return Inertia::location($to);
    }

    public function leave(Request $request, Shop $shop, LeaveWoo $leave): RedirectResponse
    {
        $this->ownerOnly($request);
        $leave();

        return back()->with('note', __('woo.left'));
    }

    private function ownerOnly(Request $request): void
    {
        abort_unless((bool) config('poshora.woo'), 404);
        $member = $request->attributes->get('member');
        abort_unless($member instanceof Member && $member->role === Role::Owner, 403);
    }
}
