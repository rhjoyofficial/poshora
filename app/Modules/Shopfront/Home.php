<?php

namespace App\Modules\Shopfront;

use App\Modules\Catalogue\Models\Product;
use App\Modules\Design\Design;
use Illuminate\Database\Eloquent\Collection;

/** The first page of a shop: its sections, each with what it shows. */
final class Home
{
    /** @return array<string, mixed> */
    public static function of(ShopPage $page): array
    {
        $front = $page->front;
        // The newest are always asked for: a category can be empty, and a shop never begins with an empty page.
        $wanted = [Design::NEWEST];
        foreach ($front->sections as $section) {
            isset($section['goods']) && $wanted[] = $section['goods'];
        }
        $groups = $page->shelf->groups($wanted);
        $newest = $groups[0];

        $sections = [];
        $main = ['cards' => [], 'more' => false, 'all' => '/products', 'first' => null];
        $n = 0;
        foreach ($front->sections as $section) {
            if (! isset($section['goods'])) {
                $sections[] = $section;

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
                $group = $newest;
                $goods = ['many' => $goods['many']] + Design::NEWEST;
            }
            $main = self::shown($goods, $group['products'], true) + ['more' => $group['more']];
            if ($main['cards'] === [] && $page->preview) {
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
