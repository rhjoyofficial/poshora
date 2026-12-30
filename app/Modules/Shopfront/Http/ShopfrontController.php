<?php

namespace App\Modules\Shopfront\Http;

use App\Http\Controllers\Controller;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Shopfront\Card;
use App\Modules\Shopfront\Models\LandingPage;
use App\Modules\Shopfront\Picture;
use App\Modules\Shopfront\Preview;
use App\Modules\Shopfront\Samples;
use App\Modules\Shopfront\ShopPage;
use App\Support\Hosts;
use App\Support\Typed;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

final class ShopfrontController extends Controller
{
    private const ON_HOME = 9;

    /** How many of the newest are looked through for them. */
    private const LOOK_THROUGH = 30;

    /** One sitemap may hold 50,000 addresses. */
    private const IN_SITEMAP = 49_000;

    public function home(ShopPage $page): Response
    {
        // The first thing people see is something they can buy, with a photo.
        $rank = fn (Product $product): int => (Card::of($product)->out ? 2 : 0) + ($product->photos->isEmpty() ? 1 : 0);
        $products = $page->shelf->newest(self::LOOK_THROUGH)->sortBy($rank)->values();
        $cards = $products->isEmpty() && $page->preview ? Samples::cards() : $products->map(Card::of(...))->all();
        $front = $page->front;

        return $page->show('home', [
            'cards' => array_slice($cards, 0, self::ON_HOME),
            'more' => count($cards) > self::ON_HOME,
            // In the orchard look the newest product can be ordered on the first page.
            'first' => $products->first(),
            'picture' => $front->picture === null
                // There the big picture stands above the first product, so it must be of that one.
                ? ($front->look === 'orchard' ? ($cards[0] ?? null)?->picture : collect($cards)->first(fn (Card $card) => $card->picture !== null)?->picture)
                : Picture::of($front->picture, (int) $front->picture_width, (int) $front->picture_height),
        ]);
    }

    public function products(Request $request, ShopPage $page): Response
    {
        $words = Str::limit(Typed::text($request, 'q'), 60, '');
        $category = $page->shelf->categories()->firstWhere('id', $request->integer('category'));
        $found = $page->shelf->search($words, $category?->id);
        abort_if($found->isEmpty() && $found->currentPage() > 1, 404);

        return $page->show('products', [
            'words' => $words, 'category' => $category, 'found' => $found,
            // Its own address for search engines: each kind and each page, without anything else that was typed.
            'query' => ($typed = http_build_query(array_filter(['category' => $category?->id, 'page' => $found->currentPage() > 1 ? $found->currentPage() : null]))) === '' ? '' : "?$typed",
            'cards' => array_map(Card::of(...), $found->items()),
        ]);
    }

    public function product(ShopPage $page, string $id): Response
    {
        $product = $page->shelf->find((int) $id) ?? abort(404);

        return $page->show('product', ['product' => $product, 'card' => $card = Card::of($product), 'pictures' => $this->pictures($product), 'event' => $this->seen($product, $card)]);
    }

    public function landing(ShopPage $page, string $slug): Response
    {
        $landing = LandingPage::query()->where('slug', $slug)->when(! $page->preview, fn ($query) => $query->where('live', true))->first() ?? abort(404);
        $product = $page->shelf->find($landing->product_id) ?? abort(404);

        return $page->show('landing', ['landing' => $landing, 'product' => $product, 'card' => $card = Card::of($product), 'pictures' => $this->pictures($product), 'event' => $this->seen($product, $card)]);
    }

    /** @return array<string, mixed> what the shop's ads may count here */
    private function seen(Product $product, Card $card): array
    {
        return ['name' => 'ViewContent', 'value' => $card->price / 100, 'goods' => [['id' => (string) $product->id, 'name' => $product->name, 'quantity' => 1, 'price' => $card->price / 100]]];
    }

    public function preview(Request $request): RedirectResponse
    {
        $pass = $request->query('pass');
        abort_if(Preview::read($request->attributes->get('shop'), $pass) === null, 404);

        $offer = $request->query('offer');
        $to = is_string($offer) && preg_match('/^[a-z0-9-]{1,60}$/D', $offer) === 1 ? "/offer/$offer" : '/';

        return redirect($to)->withCookie(ShopPage::cookie(Preview::COOKIE, (string) $pass, 60));
    }

    public function endPreview(): RedirectResponse
    {
        return redirect('/', 303)->withCookie(ShopPage::cookie(Preview::COOKIE, '', -1));
    }

    public function language(Request $request): RedirectResponse
    {
        $language = $request->input('language');
        // Only a path on this shop, never an address that somebody else has typed.
        $back = Typed::text($request, 'back');
        $back = preg_match('#^/(?![/\\\\])[^\s]*$#D', $back) === 1 ? $back : '/';

        return redirect($back, 303)->withCookie(ShopPage::cookie('lang', $language === 'en' ? 'en' : 'bn', ShopPage::A_YEAR));
    }

    public function sitemap(Request $request): Response
    {
        $host = $request->getHost();
        $paths = ['/' => null, '/products' => null];

        foreach (LandingPage::query()->where('live', true)->whereHas('product', fn ($product) => $product->where('status', 'live')->whereHas('variants'))
            ->orderByDesc('id')->limit(500)->toBase()->pluck('updated_at', 'slug') as $slug => $changed) {
            $paths["/offer/$slug"] = substr((string) $changed, 0, 10);
        }
        foreach (Product::query()->where('status', 'live')->whereHas('variants')
            ->orderByDesc('id')->limit(self::IN_SITEMAP)->toBase()->pluck('updated_at', 'id') as $id => $changed) {
            $paths["/product/$id"] = substr((string) $changed, 0, 10);
        }

        return response()->view('shopfront.sitemap', ['paths' => $paths, 'host' => $host])->header('Content-Type', 'application/xml; charset=utf-8');
    }

    public function robots(Request $request): Response
    {
        $open = $request->attributes->get('shop')->status === 'live';
        $lines = $open
            ? ['User-agent: *', 'Disallow: /basket', 'Disallow: /checkout', 'Disallow: /o/', 'Sitemap: '.Hosts::url($request->getHost(), '/sitemap.xml')]
            : ['User-agent: *', 'Disallow: /'];

        return response(implode("\n", $lines)."\n")->header('Content-Type', 'text/plain; charset=utf-8');
    }

    /** @return list<Picture> */
    private function pictures(Product $product): array
    {
        return array_values($product->photos->map(fn ($photo) => Picture::of($photo->path, $photo->width, $photo->height))->all());
    }
}
