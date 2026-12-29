<?php

namespace App\Modules\Shopfront\Http;

use App\Http\Controllers\Controller;
use App\Modules\Orders\Models\Coupon;
use App\Modules\Orders\Models\Order;
use App\Modules\Shopfront\Models\LandingPage;
use App\Modules\Shops\Models\Shop;
use App\Support\Day;
use App\Support\Hosts;
use Inertia\Inertia;
use Inertia\Response;

/** Coupons and advert pages, side by side. */
final class OfferController extends Controller
{
    private const PER_PAGE = 30;

    public function __invoke(Shop $shop): Response
    {
        $coupons = Coupon::query()->orderByDesc('active')->orderByDesc('id')->simplePaginate(self::PER_PAGE, pageName: 'coupons')->withQueryString();
        $pages = LandingPage::query()->with('product:id,name,status')->orderByDesc('live')->orderByDesc('id')->simplePaginate(self::PER_PAGE, pageName: 'pages')->withQueryString();
        $orders = Order::query()->whereIn('landing_page_id', array_map(fn (LandingPage $page) => $page->id, $pages->items()))
            ->groupBy('landing_page_id')->selectRaw('landing_page_id, count(*) as orders')->pluck('orders', 'landing_page_id');

        return Inertia::render('shopfront/offers', [
            'coupons' => array_map(fn (Coupon $coupon) => [
                'id' => $coupon->id, 'code' => $coupon->code, 'kind' => $coupon->kind, 'value' => $coupon->value,
                'least_total' => $coupon->least_total, 'used' => $coupon->used, 'use_limit' => $coupon->use_limit,
                'last_day' => Day::last($coupon->ends_at), 'state' => $coupon->state(),
            ], $coupons->items()),
            'pages' => array_map(fn (LandingPage $page) => [
                'id' => $page->id, 'headline' => $page->headline, 'product' => $page->product->name, 'url' => Hosts::url($shop->address(), "/offer/$page->slug"),
                'slug' => $page->slug, 'orders' => (int) ($orders[$page->id] ?? 0),
                'state' => ! $page->live ? 'off' : ($page->product->status === 'live' ? 'on' : 'no_product'),
            ], $pages->items()),
            'more' => [
                'coupons' => [$coupons->previousPageUrl(), $coupons->nextPageUrl()],
                'pages' => [$pages->previousPageUrl(), $pages->nextPageUrl()],
            ],
        ]);
    }
}
