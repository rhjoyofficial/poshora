<?php

namespace App\Modules\Woo\Http;

use App\Http\Controllers\Controller;
use App\Modules\Catalogue\Models\Variant;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use App\Modules\Woo\Actions\JoinWoo;
use App\Modules\Woo\Actions\LeaveWoo;
use App\Modules\Woo\Jobs\CheckWoo;
use App\Modules\Woo\Jobs\ReadWoo;
use App\Modules\Woo\Models\WooGood;
use App\Modules\Woo\Models\WooOrder;
use App\Modules\Woo\Models\WooShop;
use App\Modules\Woo\PracticeWoo;
use App\Support\Audit\AuditLog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * The WooCommerce shop of the same seller. Joining and leaving is for the owner, because it gives us
 * the keys of that shop. What comes from there is the work of everybody who may change the settings.
 */
final class WooController extends Controller
{
    public function show(Request $request, WooView $view): Response
    {
        $woo = self::offered();

        return Inertia::render('woo/index', [
            'woo' => $woo === null ? null : $view->shop($woo), 'is_owner' => self::isOwner($request), 'practice' => PracticeWoo::isOn(),
            ...($woo !== null && in_array($woo->state, ['on', 'stopped'], true) ? ['counts' => $view->counts($woo), 'waiting' => $view->waiting($woo), 'ended' => $view->ended($woo)] : []),
        ])->toResponse($request);
    }

    public function goods(Request $request, Shop $shop, WooView $view): Response
    {
        $woo = self::offered();
        if ($woo === null) {
            return to_route('woo', $shop);
        }
        $tab = in_array($request->query('tab'), WooView::TABS, true) ? $request->query('tab') : 'open';
        $page = min(1000, max(1, $request->integer('page')));
        $goods = $view->goods($woo, $tab, $page);
        $to = fn (int $page) => route('woo.goods', ['shop' => $shop, 'tab' => $tab, 'page' => $page], false);

        return Inertia::render('woo/goods', [
            'tab' => $tab, 'page' => $page, 'counts' => $view->counts($woo), 'rows' => $goods['rows'], 'listed' => $woo->listed_at !== null,
            'before' => $page > 1 ? $to($page - 1) : null, 'after' => $goods['more'] ? $to($page + 1) : null,
        ])->toResponse($request);
    }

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

    /** Asks their shop now. After a stop it first tries whether the keys still work. */
    public function again(Request $request): RedirectResponse
    {
        $woo = self::joined(['on', 'stopped']);
        if ($woo->state === 'on') {
            WooShop::query()->whereKey($woo->id)->update(['next_at' => WooShop::now(), 'goods_at' => null]);

            return back()->with('note', __('woo.asked_now'));
        }
        $this->ownerOnly($request);
        // Without keys there is nothing to try. It has to be joined again.
        abort_if($woo->keys === null, 409);
        if (WooShop::query()->whereKey($woo->id)->where('state', 'stopped')->update(['state' => 'checks', 'fault' => null]) === 1) {
            CheckWoo::dispatch($woo->shop_id, $woo->id);
        }

        return back();
    }

    public function stock(Request $request, AuditLog $audit): RedirectResponse
    {
        $on = (bool) $request->validate(['on' => ['required', 'boolean']])['on'];
        $woo = self::joined(['on']);
        // Without their list nobody has seen what would change.
        abort_if($on && $woo->listed_at === null, 409);
        DB::transaction(function () use ($woo, $on, $audit): void {
            if (WooShop::query()->whereKey($woo->id)->where('stock_on', ! $on)->update(['stock_on' => $on, 'next_at' => WooShop::now()]) === 1) {
                WooGood::query()->where('address', $woo->address)->whereNotNull('sent')->update(['sent' => null]);
                $audit->write($on ? 'woo.stock_on' : 'woo.stock_off', $woo);
            }
        });

        return back()->with('note', __($on ? 'woo.stock_on' : 'woo.stock_off'));
    }

    /** A person says which of our sizes it is, or that it is none of them. */
    public function match(Request $request, Shop $shop, string $good, AuditLog $audit): RedirectResponse
    {
        $ours = $request->validate(['variant' => ['present', 'nullable', 'integer', 'min:1']])['variant'];
        $woo = self::joined(['on', 'stopped']);
        $row = WooGood::query()->where('address', $woo->address)->findOrFail((int) $good);
        if ($ours !== null && ! Variant::query()->whereKey((int) $ours)->where('active', true)->exists()) {
            throw ValidationException::withMessages(['variant' => __('woo.no_such_goods')]);
        }
        DB::transaction(function () use ($woo, $row, $ours, $audit): void {
            $before = ['variant' => $row->variant_id];
            $row->update(['variant_id' => $ours, 'by_hand' => true, 'sent' => null, 'trouble' => false]);
            $audit->write('woo.matched', $row, $before, ['variant' => $row->variant_id]);
            WooShop::query()->whereKey($woo->id)->update(['next_at' => WooShop::now()]);
        });

        return back()->with('note', __($ours === null ? 'woo.unmatched' : 'woo.matched'));
    }

    /** The seller has dealt with an order that could not come. */
    public function handled(Shop $shop, string $row, AuditLog $audit): RedirectResponse
    {
        $woo = self::joined(['on', 'stopped']);
        $order = WooOrder::query()->where('address', $woo->address)->findOrFail((int) $row);
        DB::transaction(function () use ($woo, $order, $audit): void {
            // It can have come in this very moment.
            if (WooOrder::query()->whereKey($order->id)->where('state', 'waits')->update(['state' => 'left', 'why' => null, 'missing' => '[]', 'goods' => '{}']) === 1) {
                $audit->write('woo.handled', $order, null, ['number' => $order->shown]);
                WooShop::query()->whereKey($woo->id)->update(['next_at' => WooShop::now()]);
            }
        });

        return back();
    }

    public function practice(Request $request, Shop $shop, PracticeWoo $practice): RedirectResponse
    {
        abort_unless(PracticeWoo::isOn(), 404);
        $this->ownerOnly($request);
        $what = $request->validate(['what' => ['required', Rule::in(['join', 'buy', 'strange', 'cancel'])]])['what'];
        if ($what === 'join') {
            if (WooShop::mine() === null) {
                $practice->open($shop->id);
                $word = bin2hex(random_bytes(20));
                $woo = WooShop::query()->create([
                    'address' => PracticeWoo::ADDRESS, 'state' => 'checks', 'keys' => ['key' => 'practice', 'secret' => 'practice'], 'back_hash' => hash('sha256', "back$word"), 'back_until' => now(),
                    'door' => $word, 'door_hash' => hash('sha256', $word), 'door_secret' => $word, 'first_after' => 0,
                ]);
                CheckWoo::dispatch($shop->id, $woo->id);
            }

            return back();
        }
        match ($what) {
            'buy' => $practice->buy($shop->id), 'strange' => $practice->buy($shop->id, 30), default => $practice->cancel($shop->id)
        };
        $woo = self::joined(['on']);
        ReadWoo::dispatch($shop->id, $woo->id);

        return back()->with('note', __('woo.asked_now'));
    }

    private static function offered(): ?WooShop
    {
        abort_unless(WooShop::isOffered(), 404);

        return WooShop::mine();
    }

    /** @param list<string> $states */
    private static function joined(array $states): WooShop
    {
        $woo = self::offered();
        abort_if($woo === null || ! in_array($woo->state, $states, true), 409);

        return $woo;
    }

    private static function isOwner(Request $request): bool
    {
        $member = $request->attributes->get('member');

        return $member instanceof Member && $member->role === Role::Owner;
    }

    private function ownerOnly(Request $request): void
    {
        abort_unless(WooShop::isOffered(), 404);
        abort_unless(self::isOwner($request), 403);
    }
}
