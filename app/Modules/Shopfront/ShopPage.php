<?php

namespace App\Modules\Shopfront;

use App\Modules\Ads\AdsOnPage;
use App\Modules\Ads\Enums\AdPlace;
use App\Modules\Orders\Basket;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Shops\Models\Shop;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Cookie;

/** What every page of a shop needs, gathered in one place. */
final class ShopPage
{
    public const BASKET = 'basket';

    /** In minutes. */
    public const A_YEAR = 60 * 24 * 365;

    public readonly Shop $shop;

    public readonly ShopFront $front;

    public readonly bool $preview;

    public function __construct(private readonly Request $request, public readonly Shelf $shelf)
    {
        $this->shop = $request->attributes->get('shop');
        $this->front = ShopFront::mine();
        $look = Preview::look($request, $this->shop);
        $this->preview = $look !== null;

        if ($look !== null) {
            // Only for this page; it is never saved.
            $this->front->look = $look;
        }
    }

    public function basket(): Basket
    {
        return Basket::read($this->request->cookies->get(self::BASKET));
    }

    private AdsOnPage|false|null $ads = false;

    /** Whom this shop tells about its buyers, for the ads. Nobody while it is only looked at by its owner. */
    public function ads(): ?AdsOnPage
    {
        return $this->ads === false
            ? $this->ads = $this->preview || $this->shop->status !== 'live' ? null : AdsOnPage::for($this->request)
            : $this->ads;
    }

    /** @param array<string, mixed> $data */
    public function show(string $view, array $data = [], int $status = 200): Response
    {
        $ads = $this->ads();
        $counted = in_array($view, AdsOnPage::PAGES, true) ? $ads : null;
        $this->request->attributes->set(AdsOnPage::NOTE, $counted);
        if ($counted?->has(AdPlace::Google)) {
            Vite::useCspNonce();
        }

        $answer = response()->view("shopfront.$view", $data + [
            'shop' => $this->shop, 'front' => $this->front, 'preview' => $this->preview,
            'categories' => $this->shelf->categories(), 'pieces' => $this->basket()->pieces(),
            // Search engines see one address for each page, and no page of a shop that is not open.
            'hidden' => $this->preview || $this->shop->status !== 'live', 'main' => $this->request->getHost(),
            'ads' => $ads, 'counted' => $counted, 'event' => null,
        ], $status);

        $click = $this->request->query(AdsOnPage::CLICK);
        if ($counted?->has(AdPlace::Tiktok) && is_string($click) && preg_match(AdsOnPage::CLICK_SHAPE, $click) === 1) {
            $answer->withCookie(self::cookie(AdsOnPage::CLICK, $click, 60 * 24 * 28));
        }

        return $answer;
    }

    public static function keepBasket(Basket $basket): Cookie
    {
        return self::cookie(self::BASKET, $basket->write(), $basket->isEmpty() ? -1 : 60 * 24 * 30);
    }

    public static function cookie(string $name, string $value, int $minutes): Cookie
    {
        return new Cookie($name, $value, time() + $minutes * 60, '/', null, request()->isSecure(), true, false, 'lax');
    }
}
