<?php

namespace App\Modules\Shopfront;

use App\Modules\Ads\AdsOnPage;
use App\Modules\Ads\Enums\AdPlace;
use App\Modules\Ads\FromAd;
use App\Modules\Design\Colour;
use App\Modules\Design\Design;
use App\Modules\Design\LiveDesign;
use App\Modules\Design\Models\OwnPage;
use App\Modules\Design\Models\Turn;
use App\Modules\Design\Models\Version;
use App\Modules\News\Post;
use App\Modules\Orders\Basket;
use App\Modules\Shopfront\Http\ShopPageRules;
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

    /** The one style inside a page that its rules let through. */
    public const STYLE = 'style';

    /** In minutes. */
    public const A_YEAR = 60 * 24 * 365;

    public readonly Shop $shop;

    public readonly ShopFront $front;

    public readonly bool $preview;

    /** A piece of news that is looked at before visitors can read it. */
    public readonly ?int $news;

    /** It stands beside the tools of the seller: to look at, and nothing in it can be pressed. */
    public readonly bool $framed;

    private readonly ?Design $other;

    public function __construct(private readonly Request $request, public readonly Shelf $shelf, private readonly LiveDesign $live)
    {
        $this->shop = $request->attributes->get('shop');
        $this->front = ShopFront::mine();
        $shows = Preview::shows($request, $this->shop);
        $this->preview = $shows !== null;
        $this->framed = $request->attributes->has(Preview::FRAME);
        $this->news = Preview::news($shows);
        $this->other = $shows === null || $shows === Preview::LIVE || $this->news !== null ? null : $this->other($shows);
        // Only for this page; it is never saved.
        $this->other === null || LiveDesign::fill($this->front, $this->other);
    }

    /** A design that is not the one buyers see now. */
    private function other(string $shows): Design
    {
        [$kind, $id] = array_pad(explode('-', $shows), 2, '');

        return match ($kind) {
            'draft' => Design::read((array) (Turn::query()->whereNotNull('draft')->find((int) $id)->draft ?? abort(404))),
            'version' => Design::read((array) (Version::query()->find((int) $id)->design ?? abort(404))),
            default => $this->live->now($this->front)->with(['look' => $kind]),
        };
    }

    /** @return list<array{address: string, title: string}> the shop's own pages with a place in the foot */
    private function foot(): array
    {
        $pages = $this->other === null
            ? OwnPage::query()->where('foot', true)->orderBy('position')->get(['address', 'title'])->toArray()
            : array_filter($this->other->pages, fn (array $page) => $page['foot']);

        return array_values(array_map(fn (array $page) => ['address' => $page['address'], 'title' => $page['title']], $pages));
    }

    /** @return array{title: string, text: string}|null */
    public function own(string $address): ?array
    {
        if ($this->other !== null) {
            return array_find($this->other->pages, fn (array $page) => $page['address'] === $address);
        }
        $page = OwnPage::query()->where('address', $address)->first();

        return $page === null ? null : ['title' => $page->title, 'text' => $page->text];
    }

    /** The seller's colour as a style of the page. The browser is told its sign, so no other style works. */
    private function style(): ?string
    {
        if ($this->front->colour === null || ! in_array($this->front->look, ShopFront::LOOKS, true)) {
            return null;
        }
        $colour = Colour::on($this->front->look, $this->front->colour);

        return ':root[data-look]{--color-brand:'.$colour->hex.';--color-on-brand:'.Colour::PAGES[$this->front->look].';--color-tint:'.$colour->soft.'}';
    }

    public function basket(): Basket
    {
        return Basket::read($this->request->cookies->get(self::BASKET));
    }

    /** Only a page with a tool may have a frame in it. */
    public function hasTools(): void
    {
        $this->request->attributes->set(ShopPageRules::TOOLS, true);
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

        $style = $this->style();
        $this->request->attributes->set(self::STYLE, $style);

        $answer = response()->view("shopfront.$view", $data + [
            'shop' => $this->shop, 'front' => $this->front, 'preview' => $this->preview, 'framed' => $this->framed, 'style' => $style, 'foot' => $this->foot(),
            'categories' => $this->front->sells ? $this->shelf->categories() : collect(), 'pieces' => $this->basket()->pieces(),
            // Search engines see one address for each page, and no page of a shop that is not open.
            'hidden' => $this->preview || $this->shop->status !== 'live', 'main' => $this->request->getHost(),
            'book' => $this->front->form()['title'] ?? null, 'news' => $this->shop->status !== 'closed' && Post::shown()->exists(), 'ads' => $ads, 'counted' => $counted, 'event' => null,
            'logo' => $this->front->logo === null ? null : Picture::of($this->front->logo, (int) $this->front->logo_width, (int) $this->front->logo_height),
        ], $status);

        $click = $this->request->query(AdsOnPage::CLICK);
        if ($counted?->has(AdPlace::Tiktok) && is_string($click) && preg_match(AdsOnPage::CLICK_SHAPE, $click) === 1) {
            $answer->withCookie(self::cookie(AdsOnPage::CLICK, $click, 60 * 24 * 28));
        }

        if (! $this->preview && ($from = FromAd::inAddress($this->request)) !== null) {
            $answer->withCookie(self::cookie(FromAd::COOKIE, $from->write(), 60 * 24 * FromAd::DAYS));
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
