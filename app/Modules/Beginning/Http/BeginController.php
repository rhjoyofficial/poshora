<?php

namespace App\Modules\Beginning\Http;

use App\Http\Controllers\Controller;
use App\Modules\Accounts\Models\User;
use App\Modules\Beginning\Actions\ArrangeShop;
use App\Modules\Beginning\Actions\DraftShop;
use App\Modules\Beginning\Draft;
use App\Modules\Beginning\Kind;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Shopfront\Site;
use App\Modules\Shops\Models\Shop;
use App\Support\Money;
use App\Support\Phone;
use App\Support\Stamp;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** The first page of a new shop: say what you sell, look at a beginning, say yes or do it later. */
final class BeginController extends Controller
{
    /** 10,000 taka, as in the settings and in the database. */
    private const MOST_DELIVERY = 1_000_000;

    public function show(Request $request, Shop $shop): Response|RedirectResponse
    {
        // Once buyers have seen it, the look page is the place to change things.
        if ($shop->status !== 'draft') {
            return to_route('today', $shop);
        }
        $front = ShopFront::mine();
        $money = fn (?int $value) => $value === null ? '' : Money::show($value);

        return Inertia::render('shops/begin', [
            'kinds' => array_column(Kind::cases(), 'value'), 'sites' => array_column(Draft::SITES, 'value'), 'looks' => ShopFront::LOOKS, 'most' => Kind::CATEGORIES,
            'phone' => Phone::local($front->phone ?? $this->person($request)->phone),
            'now' => [
                'delivery_dhaka' => $money($front->delivery_dhaka), 'delivery_outside' => $money($front->delivery_outside),
                'show_phone' => $front->show_phone, 'seen' => Stamp::of($front, ArrangeShop::FIELDS),
            ],
        ]);
    }

    public function draft(Request $request, Shop $shop, DraftShop $draft): JsonResponse
    {
        $typed = $request->validate([
            'about' => ['nullable', 'string', 'max:1000', 'required_without_all:kind,site'],
            'kind' => ['nullable', Rule::enum(Kind::class)],
            'site' => ['nullable', Rule::enum(Site::class)->only(Draft::SITES)],
        ], ['about.required_without_all' => __('first.say_something')]);

        if (($site = Site::tryFrom($typed['site'] ?? '')) !== null) {
            return response()->json(Draft::ofSite($site, trim($typed['about'] ?? '')));
        }

        return response()->json($draft($shop->name, trim($typed['about'] ?? ''), Kind::tryFrom($typed['kind'] ?? ''), (int) $this->person($request)->id));
    }

    public function use(Request $request, Shop $shop, ArrangeShop $arrange): RedirectResponse
    {
        $typed = $request->validate([
            'look' => ['required', 'string', Rule::in(ShopFront::LOOKS)],
            'headline' => ['nullable', 'string', 'max:80'], 'intro' => ['nullable', 'string', 'max:200'],
            'categories' => ['present', 'array', 'list', 'max:'.Kind::CATEGORIES], 'categories.*' => ['nullable', 'string', 'max:60'],
            'delivery_dhaka' => ['nullable', 'string', 'max:20', 'required_with:delivery_outside'], 'delivery_outside' => ['nullable', 'string', 'max:20', 'required_with:delivery_dhaka'],
            'show_phone' => ['required', 'boolean'],
            'site' => ['nullable', Rule::enum(Site::class)->only(Draft::SITES)], 'sells' => ['required_with:site', 'boolean'],
        ], ['delivery_dhaka.required_with' => __('seller.both_charges'), 'delivery_outside.required_with' => __('seller.both_charges')]);

        $front = ['look' => $typed['look'], 'headline' => $typed['headline'] ?? null, 'intro' => $typed['intro'] ?? null, 'show_phone' => (bool) $typed['show_phone']];
        foreach (['delivery_dhaka', 'delivery_outside'] as $name) {
            $front[$name] = isset($typed[$name]) ? $this->charge($name, $typed[$name]) : null;
        }
        $site = Site::tryFrom($typed['site'] ?? '');
        if ($site !== null) {
            $front += ['site' => $site, 'sells' => (bool) ($typed['sells'] ?? false)];
        } elseif (in_array(ShopFront::mine()->site, Draft::SITES, true)) {
            // Another kind was tried here before, and now it is a shop after all.
            $front += ['site' => Site::Shop, 'sells' => true];
        }
        if ($front['show_phone']) {
            $front['phone'] = ShopFront::mine()->phone ?? $this->person($request)->phone;
        }
        $categories = array_values(array_filter(array_map(fn (?string $name) => trim((string) $name), $typed['categories']), fn (string $name) => $name !== ''));

        return $arrange($shop, $front, $categories, $request->input('seen'), $site === null ? null : Draft::sectionOf($site))
            ? to_route('today', $shop)->with('note', __($site === null || ($front['sells'] ?? true) ? 'first.arranged' : 'first.arranged_site'))
            : to_route('look', $shop);
    }

    private function charge(string $field, string $typed): int
    {
        $charge = Money::read($typed) ?? throw ValidationException::withMessages([$field => __('products.money_wrong')]);

        return $charge <= self::MOST_DELIVERY ? $charge : throw ValidationException::withMessages([$field => __('seller.delivery_most')]);
    }

    private function person(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : abort(403);
    }
}
