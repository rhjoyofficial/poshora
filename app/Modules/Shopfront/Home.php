<?php

namespace App\Modules\Shopfront;

use App\Modules\Catalogue\Models\Product;
use App\Modules\Design\Design;
use App\Modules\Design\Tools;
use App\Modules\News\Post;
use Illuminate\Database\Eloquent\Collection;

/** The first page of a shop: its sections, each with what it shows. */
final class Home
{
    /** So many news stand on the first page: a large one and two rows. */
    private const POSTS = 5;

    /** @return array<string, mixed> */
    public static function of(ShopPage $page): array
    {
        $front = $page->front;
        // The newest are always asked for: a category can be empty, and a shop never begins with an empty page.
        $wanted = [Design::NEWEST];
        foreach ($front->sections as $section) {
            isset($section['goods']) && $wanted[] = $section['goods'];
        }
        $groups = $front->sells ? $page->shelf->groups($wanted) : [];

        $tools = Tools::there($front->sections);
        $tools === [] || $page->hasTools();

        $sections = [];
        $main = ['cards' => [], 'more' => false, 'all' => '/products', 'first' => null];
        $n = 0;
        foreach ($front->sections as $section) {
            if ($section['kind'] === 'tool') {
                // One that is gone or switched off leaves no empty place.
                in_array($section['tool'], $tools, true) && $sections[] = $section + ['address' => "/tool/{$section['tool']}?".http_build_query(array_filter(['look' => $front->look, 'colour' => ltrim((string) $front->colour, '#')]))];

                continue;
            }
            if ($section['kind'] === 'posts') {
                $posts = Post::shown()->limit(self::POSTS + 1)->get();
                // Without any news there is nothing to see, except for the seller who has just put it in.
                if ($posts->isNotEmpty() || $page->preview) {
                    $sections[] = $section + ['posts' => $posts->take(self::POSTS), 'more' => $posts->count() > self::POSTS];
                }

                continue;
            }
            if (! isset($section['goods'])) {
                $sections[] = $section;

                continue;
            }
            if (! $front->sells) {
                // The headline stays, rows of goods wait until the site sells again.
                $section['kind'] === Design::MAIN && $sections[] = $section;

                continue;
            }
            $goods = $section['goods'];
            $group = $groups[++$n];
            if ($section['kind'] !== Design::MAIN) {
                $shown = self::shown($goods, $group['products'], false) + ['more' => $group['more']];
                $shown['cards'] === [] || $sections[] = $section + $shown;

                continue;
            }
            if ($group['products']->isEmpty()) {
                $group = $groups[0];
                $goods = ['many' => $goods['many']] + Design::NEWEST;
            }
            $main = self::shown($goods, $group['products'], true) + ['more' => $group['more']];
            if ($main['cards'] === [] && $page->preview && $front->site->isShop()) {
                $main['cards'] = Samples::cards();
            }
            $sections[] = $section;
        }

        return $main + [
            'sections' => $sections,
            'picture' => $front->picture === null
                // In the orchard look the big picture stands above the first product, so it must be of that one.
                ? ($front->look === 'orchard' ? ($main['cards'][0] ?? null)?->picture : array_find($main['cards'], fn (Card $card) => $card->picture !== null)?->picture)
                : Picture::of($front->picture, (int) $front->picture_width, (int) $front->picture_height),
        ];
    }

    /**
     * @param  array{which: string, category: int|null, products: list<int>, many: int}  $goods
     * @param  Collection<int, Product>  $products
     * @return array{cards: list<Card>, all: string, first: Product|null}
     */
    private static function shown(array $goods, Collection $products, bool $top): array
    {
        if ($goods['which'] !== 'chosen') {
            // What can be bought comes first. At the top of the page a photo counts too.
            $products = $products->sortBy(fn (Product $product): int => (Card::of($product)->out ? 2 : 0) + ($top && $product->photos->isEmpty() ? 1 : 0));
        }
        $products = $products->take($goods['many'])->values();

        return [
            'cards' => array_values($products->map(Card::of(...))->all()),
            'all' => $goods['which'] === 'category' ? "/products?category={$goods['category']}" : '/products',
            'first' => $products->first(),
        ];
    }
}
