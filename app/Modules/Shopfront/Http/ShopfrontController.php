<?php

namespace App\Modules\Shopfront\Http;

use App\Http\Controllers\Controller;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Design\Models\OwnPage;
use App\Modules\News\Post;
use App\Modules\Reviews\Stars;
use App\Modules\Shopfront\Card;
use App\Modules\Shopfront\Home;
use App\Modules\Shopfront\Models\LandingPage;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Shopfront\Picture;
use App\Modules\Shopfront\Preview;
use App\Modules\Shopfront\ShopPage;
use App\Modules\Shopfront\Site;
use App\Support\Hosts;
use App\Support\Typed;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

final class ShopfrontController extends Controller
{
    /** One sitemap may hold 50,000 addresses. */
    private const IN_SITEMAP = 47_000;

    public function home(ShopPage $page): Response
    {
        $home = Home::of($page);
        // A shop for one product begins with it: the first one of the rows at the top, or the newest.
        $only = $page->front->site === Site::Single && $home['first'] !== null ? $page->shelf->find($home['first']->id) : null;

        return $page->show('home', ['one' => $only !== null] + ($only === null ? [] : $this->about($only)) + $home);
    }

    public function own(ShopPage $page, string $address): Response
    {
        return $page->show('own', ['own' => $page->own($address) ?? abort(404)]);
    }

    /** A draft inside the admin: the first page or one of the shop's own. */
    public function draft(ShopPage $page, ?string $address = null): Response
    {
        return $address === null ? $this->home($page) : $this->own($page, $address);
    }

    public function products(Request $request, ShopPage $page): Response
    {
        $words = Str::limit(Typed::text($request, 'q'), 60, '');
        $category = $page->shelf->categories()->firstWhere('id', $request->integer('category'));
        $only = Typed::text($request, 'only');
        $filters = $page->shelf->filters($only);
        $only = isset($filters[$only]) ? $only : null;
        $found = $page->shelf->search($words, $category?->id, $only);
        abort_if($found->isEmpty() && $found->currentPage() > 1, 404);

        return $page->show('products', [
            'words' => $words, 'category' => $category, 'found' => $found, 'filters' => $filters, 'only' => $only,
            // Its own address for search engines: each kind and each page, without anything else that was typed. Two choices at once are too many pages to be found.
            'query' => ($typed = http_build_query(array_filter(['category' => $category?->id, 'only' => $category === null ? $only : null, 'page' => $found->currentPage() > 1 ? $found->currentPage() : null]))) === '' ? '' : "?$typed",
            'cards' => array_map(Card::of(...), $found->items()),
        ]);
    }

    public function product(ShopPage $page, string $id): Response
    {
        $product = $page->shelf->find((int) $id) ?? abort(404);

        return $page->show('product', $this->about($product));
    }

    /** @return array<string, mixed> everything that a page with its order button shows of a product */
    private function about(Product $product): array
    {
        $card = Card::of($product);
        $stars = Stars::of($product->id);

        return ['product' => $product, 'card' => $card, 'pictures' => $this->pictures($product), 'event' => $this->seen($product, $card), 'stars' => $stars, 'reviews' => $stars->count > 0 ? Stars::shown($product->id) : null];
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
        $shows = Preview::read($request->attributes->get('shop'), $pass) ?? abort(404);
        $news = Preview::news($shows);

        $offer = $request->query('offer');
        $to = match (true) {
            $news !== null => "/news/$news",
            is_string($offer) && preg_match('/^[a-z0-9-]{1,60}$/D', $offer) === 1 => "/offer/$offer",
            default => '/',
        };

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
        $front = ShopFront::mine();
        $sells = $front->sells;
        $paths = $sells ? ['/' => null, '/products' => null] : ['/' => null];
        if ($front->form() !== null) {
            $paths['/book'] = null;
        }

        foreach (OwnPage::query()->orderBy('position')->pluck('address') as $address) {
            $paths["/page/$address"] = null;
        }
        foreach (Post::shown()->limit(Post::MOST)->toBase()->pluck('updated_at', 'id') as $id => $changed) {
            $paths['/news'] ??= null;
            $paths["/news/$id"] = substr((string) $changed, 0, 10);
        }
        foreach (! $sells ? [] : LandingPage::query()->where('live', true)->whereHas('product', fn ($product) => $product->where('status', 'live')->whereHas('variants'))
            ->orderByDesc('id')->limit(500)->toBase()->pluck('updated_at', 'slug') as $slug => $changed) {
            $paths["/offer/$slug"] = substr((string) $changed, 0, 10);
        }
        foreach (! $sells ? [] : Product::query()->where('status', 'live')->whereHas('variants')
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
