<?php

namespace App\Modules\Import\Sources;

use App\Modules\Import\Found;
use App\Modules\Import\Kind;
use App\Modules\Import\Source;
use App\Support\Money;
use App\Support\SiteFailed;
use App\Support\StrangerSite;

/** The open list of a Shopify shop. It says nothing about the number of pieces. */
final class Shopify implements Source
{
    public function read(StrangerSite $site, string $address): ?iterable
    {
        $root = 'https://'.StrangerSite::host($address);
        $first = $this->page($site, $root, 1);

        return $first === null ? null : $this->all($site, $root, $first);
    }

    /**
     * @param  list<array<mixed>>  $products
     * @return iterable<Found>
     */
    private function all(StrangerSite $site, string $root, array $products): iterable
    {
        try {
            $about = Json::read($site->get("$root/meta.json"));
        } catch (SiteFailed $e) {
            in_array($e->why, ['address', 'unknown', 'time'], true) && throw $e;
            $about = [];
        }
        // These shops are all over the world. When this one does not say its currency, the seller is asked.
        $money = Json::text($about['currency'] ?? null) ?: '?';

        for ($page = 2; $products !== [] && $page < 10; $page++) {
            foreach ($products as $product) {
                yield $this->one($product, $root, $money);
            }
            $products = count($products) < 250 ? [] : $this->page($site, $root, $page) ?? [];
        }
    }

    /** @return list<array<mixed>>|null */
    private function page(StrangerSite $site, string $root, int $page): ?array
    {
        try {
            $list = Json::read($site->get("$root/products.json?limit=250&page=$page", 8_388_608))['products'] ?? null;
        } catch (SiteFailed $e) {
            return $e->why === 'unwelcome' || $page > 1 ? null : throw $e;
        }

        return is_array($list) ? array_values(array_filter(array_slice($list, 0, 250), is_array(...))) : null;
    }

    /** @param array<mixed> $product */
    private function one(array $product, string $root, ?string $money): Found
    {
        $names = array_map(fn (mixed $option) => Json::text(is_array($option) ? $option['name'] ?? '' : $option), array_values((array) ($product['options'] ?? [])));
        $plain = $names === [] || $names === ['Title'];
        $kinds = [];
        foreach ((array) ($product['variants'] ?? []) as $kind) {
            if (! is_array($kind)) {
                continue;
            }
            $price = Money::read(Json::text($kind['price'] ?? null));
            $before = Money::read(Json::text($kind['compare_at_price'] ?? null));
            $less = $price !== null && $before !== null && $before > $price;
            // They allow three options, we have two: the last two become one.
            $rest = array_filter([Json::text($kind['option2'] ?? null), Json::text($kind['option3'] ?? null)], fn (string $text) => $text !== '');
            $kinds[] = new Kind(
                $plain ? '' : Json::text($kind['option1'] ?? null), implode(' / ', $rest), Json::text($kind['sku'] ?? null) ?: null,
                $less ? $before : $price, $less ? $price : null, match ($kind['available'] ?? null) {
                    true => 'in', false => 'out', default => 'unknown'
                },
            );
        }
        $photos = array_map(fn (mixed $photo) => is_array($photo) ? StrangerSite::join($root.'/', Json::text($photo['src'] ?? null)) : null, (array) ($product['images'] ?? []));

        return Found::of("$root/".Json::text($product['id'] ?? $product['handle'] ?? null), Json::text($product['title'] ?? null), Json::text($product['body_html'] ?? null), Json::text($product['product_type'] ?? null),
            $plain ? null : $names[0], count($names) > 1 ? implode(' / ', array_slice($names, 1)) : null, $kinds, array_values(array_filter($photos)), $money);
    }
}
