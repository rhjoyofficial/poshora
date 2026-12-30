<?php

namespace App\Modules\Import\Sources;

use App\Modules\Import\Found;
use App\Modules\Import\Kind;
use App\Modules\Import\Source;
use App\Support\Money;
use App\Support\SiteFailed;
use App\Support\StrangerSite;

/** The open list of a WooCommerce shop. */
final class Woo implements Source
{
    private const PATH = '/wp-json/wc/store/v1/products?per_page=100';

    public function read(StrangerSite $site, string $address): ?iterable
    {
        $root = 'https://'.StrangerSite::host($address);
        $first = $this->list($site, $root.self::PATH.'&page=1');

        return $first === null ? null : $this->all($site, $root, $first);
    }

    /**
     * @param  list<array<mixed>>  $products
     * @return iterable<Found>
     */
    private function all(StrangerSite $site, string $root, array $products): iterable
    {
        for ($page = 2; $products !== [] && $page < 12; $page++) {
            foreach ($products as $product) {
                yield $this->one($site, $root, $product);
            }
            $products = count($products) < 100 ? [] : $this->list($site, $root.self::PATH."&page=$page") ?? [];
        }
    }

    /** @return list<array<mixed>>|null */
    private function list(StrangerSite $site, string $url): ?array
    {
        try {
            $page = $site->get($url, 8_388_608);
        } catch (SiteFailed $e) {
            return $e->why === 'unwelcome' ? null : throw $e;
        }
        $list = Json::read($page);

        return $page->isGood() && str_contains($page->kind, 'json') && array_is_list($list) ? array_values(array_filter(array_slice($list, 0, 100), is_array(...))) : null;
    }

    /** @param array<mixed> $product */
    private function one(StrangerSite $site, string $root, array $product): Found
    {
        $id = Json::text($product['id'] ?? null);
        [$names, $values] = $this->options((array) ($product['variations'] ?? []));
        $kinds = [];
        if ($values !== [] && ctype_digit($id)) {
            foreach ($this->list($site, $root.self::PATH."&type=variation&parent=$id") ?? [] as $kind) {
                $mine = $values[Json::text($kind['id'] ?? null)] ?? null;
                $mine !== null && $kinds[] = $this->kind($kind, $mine[0] ?? '', implode(' / ', array_slice($mine, 1)));
            }
        }
        // Without its kinds the product still comes, with a question about the price.
        if ($kinds === []) {
            $names = [];
            $kinds = [$values === [] ? $this->kind($product, '', '') : new Kind(stock: ($product['is_in_stock'] ?? null) === false ? 'out' : 'unknown')];
        }
        $photos = array_map(fn (mixed $photo) => is_array($photo) ? StrangerSite::join("$root/", Json::text($photo['src'] ?? null)) : null, (array) ($product['images'] ?? []));
        $category = ((array) ($product['categories'] ?? []))[0] ?? null;
        $text = Json::text($product['description'] ?? null) ?: Json::text($product['short_description'] ?? null);

        return Found::of("$root/$id", Json::text($product['name'] ?? null), $text, is_array($category) ? Json::text($category['name'] ?? null) : null,
            $names[0] ?? null, count($names) > 1 ? implode(' / ', array_slice($names, 1)) : null, $kinds, array_values(array_filter($photos)),
            Json::text(((array) ($product['prices'] ?? []))['currency_code'] ?? null) ?: null, $names !== [] && count($values) > count($kinds));
    }

    /**
     * @param  array<mixed>  $variations
     * @return array{list<string>, array<string, list<string>>} the names of the options, and their values by variation
     */
    private function options(array $variations): array
    {
        $names = [];
        $values = [];
        foreach ($variations as $one) {
            $mine = [];
            foreach (is_array($one) ? (array) ($one['attributes'] ?? []) : [] as $attribute) {
                if (is_array($attribute)) {
                    $mine[Json::text($attribute['name'] ?? null)] = Json::text($attribute['value'] ?? null);
                }
            }
            if ($mine !== [] && is_array($one)) {
                $names = $names ?: array_keys($mine);
                $values[Json::text($one['id'] ?? null)] = array_values($mine);
            }
        }

        return [array_map(strval(...), $names), $values];
    }

    /** @param array<mixed> $one */
    private function kind(array $one, string $option1, string $option2): Kind
    {
        $prices = (array) ($one['prices'] ?? []);
        $unit = $prices['currency_minor_unit'] ?? 2;
        $read = function (string $key) use ($prices, $unit): ?int {
            $text = Json::text($prices[$key] ?? null);
            if (! ctype_digit($text) || strlen($text) > 13 || ! is_int($unit) || $unit < 0 || $unit > 4) {
                return null;
            }
            $poisha = intdiv((int) $text * 100, 10 ** $unit);

            return $poisha > Money::MOST ? null : $poisha;
        };
        [$price, $regular] = [$read('price'), $read('regular_price')];
        $less = $price !== null && $regular !== null && $regular > $price;
        $left = $one['low_stock_remaining'] ?? null;

        return new Kind($option1, $option2, Json::text($one['sku'] ?? null) ?: null, $less ? $regular : $price, $less ? $price : null, match ($one['is_in_stock'] ?? null) {
            true => 'in', false => 'out', default => 'unknown'
        }, is_int($left) && $left > 0 && $left <= 1_000_000 ? $left : null);
    }
}
