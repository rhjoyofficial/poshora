<?php

namespace App\Modules\Import\Sources;

use App\Modules\Import\Found;
use App\Modules\Import\Kind;
use App\Modules\Import\Source;
use App\Support\Html;
use App\Support\Money;
use App\Support\Page;
use App\Support\SiteFailed;
use App\Support\StrangerSite;

/** Reads what a product page tells search engines and Facebook about itself. */
final class ProductPages implements Source
{
    private const LOOKS_RIGHT = '#/(?:products?|product-page|item|items|shop|p)/[^/?]#i';

    public function read(StrangerSite $site, string $address): ?iterable
    {
        $pages = $this->pages($site, $address);

        return $pages === [] ? null : $this->all($site, $pages);
    }

    /**
     * @param  list<string>  $pages
     * @return iterable<Found|null>
     */
    private function all(StrangerSite $site, array $pages): iterable
    {
        $silent = 0;
        foreach ($pages as $address) {
            try {
                $page = $site->get($address);
                $found = $page->isGood() ? $this->one($page) : null;
                $silent = 0;
            } catch (SiteFailed $e) {
                // One page may fail. A site that stopped answering is left alone.
                if (++$silent === 5 || $e->why === 'time') {
                    throw $e;
                }
                $found = null;
            }
            yield $found;
        }
    }

    /** @return list<string> */
    private function pages(StrangerSite $site, string $address): array
    {
        $host = (string) StrangerSite::host($address);
        $home = "https://$host/";
        $found = [];
        $maps = [$home.'sitemap.xml'];
        for ($i = 0; $i < count($maps) && $i < 12; $i++) {
            try {
                $page = $site->get($maps[$i], 12_582_912);
            } catch (SiteFailed $e) {
                if (in_array($e->why, ['address', 'unknown', 'time'], true)) {
                    throw $e;
                }

                continue;
            }
            preg_match_all('#<loc>\s*+(?:<!\[CDATA\[\s*+)?([^<\s\]]{1,2000}+)#i', $page->isGood() ? $page->body : '', $links);
            $links = array_map(fn (string $link) => html_entity_decode($link, ENT_QUOTES | ENT_XML1), $links[1]);
            if (stripos($page->body, '<sitemapindex') !== false) {
                // The one with the products first.
                usort($links, fn (string $a, string $b) => (int) str_contains($b, 'product') <=> (int) str_contains($a, 'product'));
                array_push($maps, ...array_slice($links, 0, 12));
            } else {
                array_push($found, ...$links);
            }
            if (count($found) > 5000) {
                break;
            }
        }

        $found = $this->ofThisSite(array_slice($found, 0, 20_000), $host);
        if ($found !== []) {
            return $found;
        }

        // No map: the links on the page the person named, and that page itself.
        $page = $site->get($address);
        $tags = $page->isGood() ? (new Html($page->body))->tags('a') : [];
        $links = array_map(fn (string $tag) => StrangerSite::join($page->url, Html::value($tag, 'href') ?? ''), $tags);
        $there = $page->isGood() && $this->one($page) !== null ? [$page->url] : [];

        return array_values(array_unique([...$there, ...$this->ofThisSite(array_filter($links), $host)]));
    }

    /**
     * @param  array<string>  $links
     * @return list<string>
     */
    private function ofThisSite(array $links, string $host): array
    {
        $bare = fn (string $name): string => preg_replace('/^www\./', '', $name) ?? $name;

        return array_values(array_unique(array_map(fn (string $link) => explode('#', $link, 2)[0],
            array_filter($links, fn (string $link) => preg_match(self::LOOKS_RIGHT, $link) === 1 && $bare((string) StrangerSite::host($link)) === $bare($host)))));
    }

    private function one(Page $page): ?Found
    {
        $html = new Html($page->body);
        $nodes = [];
        foreach (array_slice($html->scripts('application/ld+json'), 0, 30) as $block) {
            $this->collect(Json::decode(trim($block)), $nodes);
        }
        $tags = $this->tags($html);
        $category = $this->category($nodes);
        $products = array_values(array_filter($nodes, fn (array $node) => $this->is($node, 'ProductGroup'))) ?: array_values(array_filter($nodes, fn (array $node) => $this->is($node, 'Product')));

        // The first product is the page's own. Others are "people also look at".
        return $products === [] ? $this->fromShareTags($page, $tags, $category) : $this->fromProduct($products[0], $page, $tags, $category);
    }

    /**
     * @param  array<mixed>  $data
     * @param  list<array<mixed>>  $nodes
     */
    private function collect(array $data, array &$nodes, int $deep = 0): void
    {
        if (count($nodes) > 300 || $deep > 3) {
            return;
        }
        if (isset($data['@type'])) {
            $nodes[] = $data;
        }
        foreach (array_is_list($data) ? $data : [...array_values((array) ($data['@graph'] ?? [])), $data['mainEntity'] ?? null] as $inner) {
            is_array($inner) && $this->collect($inner, $nodes, $deep + 1);
        }
    }

    /** @param array<mixed> $node */
    private function is(array $node, string $type): bool
    {
        return array_intersect((array) ($node['@type'] ?? null), [$type, "https://schema.org/$type", "http://schema.org/$type"]) !== [];
    }

    /** @param list<array<mixed>> $nodes */
    private function category(array $nodes): ?string
    {
        foreach ($nodes as $node) {
            $steps = $this->is($node, 'BreadcrumbList') ? array_values(array_filter((array) ($node['itemListElement'] ?? []), is_array(...))) : [];
            // Home, category, product. Shorter ones do not name a category.
            if (count($steps) > 2) {
                $step = $steps[count($steps) - 2];

                return Json::text($step['name'] ?? (is_array($step['item'] ?? null) ? $step['item']['name'] ?? null : null)) ?: null;
            }
        }

        return null;
    }

    /**
     * @param  array<mixed>  $product
     * @param  array<string, string>  $tags
     */
    private function fromProduct(array $product, Page $page, array $tags, ?string $category): Found
    {
        $kinds = [];
        $names = [];
        $name = Json::text($product['name'] ?? null);
        foreach (array_filter((array) ($product['hasVariant'] ?? []), is_array(...)) as $kind) {
            $mine = array_filter(['Colour' => Json::text($kind['color'] ?? null), 'Size' => Json::text(is_array($kind['size'] ?? null) ? $kind['size']['name'] ?? null : $kind['size'] ?? null)], fn (string $text) => $text !== '')
                ?: ['Kind' => self::without($name, Json::text($kind['name'] ?? null))];
            $names = $names ?: array_keys($mine);
            $kinds[] = $this->kind($this->offers($kind['offers'] ?? null)[0] ?? [], Json::text($kind['sku'] ?? null), array_values($mine));
        }
        $offers = $this->offers($product['offers'] ?? null);
        if ($kinds === []) {
            $prices = array_unique(array_filter(array_map(fn (array $offer) => $this->money($offer['price'] ?? null), $offers)));
            $named = array_unique(array_filter(array_map(fn (array $offer) => Json::text($offer['name'] ?? null), $offers)));
            // Several offers are kinds only if each has a name of its own. Else it is one product with more than one price.
            $many = count($offers) > 1 && count($named) === count($offers);
            $names = $many ? ['Kind'] : [];
            $kinds = $many
                ? array_map(fn (array $offer) => $this->kind($offer, Json::text($offer['sku'] ?? null), [self::without($name, Json::text($offer['name']))]), $offers)
                : [$this->kind(count($prices) > 1 ? ['price' => null] + $offers[0] : $offers[0] ?? [], Json::text($product['sku'] ?? null), [])];
        }
        $photos = array_map(fn (mixed $photo) => StrangerSite::join($page->url, Json::text(is_array($photo) ? $photo['url'] ?? $photo['contentUrl'] ?? null : $photo)),
            isset($product['image']) && is_array($product['image']) && ! array_is_list($product['image']) ? [$product['image']] : (array) ($product['image'] ?? []));
        // Every place where a currency can stand, of every kind. Two that differ are a question.
        $money = array_merge(...array_map($this->currencies(...), $offers), ...array_map(
            fn (array $kind) => array_merge(...array_map($this->currencies(...), $this->offers($kind['offers'] ?? null))),
            array_values(array_filter((array) ($product['hasVariant'] ?? []), is_array(...))),
        ));
        $said = $product['category'] ?? null;
        $path = is_string($said) ? array_map(trim(...), explode('>', strtr(substr($said, 0, 500), '/', '>'))) : [];

        return Found::of($page->url, $name, Json::text($product['description'] ?? null), $category ?? (end($path) ?: null),
            $names[0] ?? null, $names[1] ?? null, $kinds, array_values(array_filter($photos)) ?: $this->photosOfTags($page, $tags), Found::oneCurrency($money) ?? Found::oneCurrency($this->currenciesOfTags($tags)));
    }

    /** Many sites write "Mustard Oil 5L" as the size of "Mustard Oil". */
    private static function without(string $name, string $kind): string
    {
        $rest = $name !== '' && stripos($kind, $name) === 0 ? trim(substr($kind, strlen($name)), " \t-:,/|()") : $kind;

        return $rest === '' ? $kind : $rest;
    }

    /** @return list<array<mixed>> */
    private function offers(mixed $offers): array
    {
        $list = is_array($offers) ? (array_is_list($offers) ? $offers : [$offers]) : [];
        $all = [];
        foreach (array_filter($list, is_array(...)) as $offer) {
            $inner = array_filter(is_array($offer['offers'] ?? null) ? (array_is_list($offer['offers']) ? $offer['offers'] : [$offer['offers']]) : [], is_array(...));
            if ($inner !== []) {
                // What the offer around them says about money counts for each of them.
                $around = array_filter(['priceCurrency' => Found::oneCurrency($this->currencies($offer))]);
                array_push($all, ...array_map(fn (array $one) => $one + $around, array_values($inner)));
            } else {
                // "From 300 to 500" is no price. Both ends the same is one.
                $low = $offer['lowPrice'] ?? null;
                $all[] = $offer + (isset($offer['price']) || $low === null || $low != ($offer['highPrice'] ?? $low) ? [] : ['price' => $low]);
            }
        }

        return array_slice($all, 0, 200);
    }

    /**
     * @param  array<mixed>  $offer
     * @return list<string>
     */
    private function currencies(array $offer): array
    {
        $specs = is_array($offer['priceSpecification'] ?? null) ? $offer['priceSpecification'] : [];
        $all = [$offer, ...array_filter(array_is_list($specs) ? $specs : [$specs], is_array(...))];

        return array_values(array_filter(array_map(fn (array $one) => Json::text($one['priceCurrency'] ?? null), $all), fn (string $said) => $said !== ''));
    }

    /**
     * @param  array<string, string>  $tags
     * @return list<string|null>
     */
    private function currenciesOfTags(array $tags): array
    {
        return [$tags['product:price:currency'] ?? null, $tags['og:price:currency'] ?? null, $tags['product:sale_price:currency'] ?? null];
    }

    /**
     * @param  array<mixed>  $offer
     * @param  list<string>  $options
     */
    private function kind(array $offer, string $code, array $options): Kind
    {
        $price = $this->money($offer['price'] ?? null);
        $before = null;
        $specs = $offer['priceSpecification'] ?? [];
        foreach (is_array($specs) ? (array_is_list($specs) ? $specs : [$specs]) : [] as $spec) {
            if (is_array($spec)) {
                $old = preg_match('/(?:ListPrice|StrikethroughPrice|MSRP|SRP)$/', Json::text($spec['priceType'] ?? null)) === 1;
                $old ? $before = $this->money($spec['price'] ?? null) : $price ??= $this->money($spec['price'] ?? null);
            }
        }
        $less = $price !== null && $before !== null && $before > $price;
        $level = $offer['inventoryLevel'] ?? null;
        $pieces = Json::text(is_array($level) ? $level['value'] ?? null : $level);

        return new Kind($options[0] ?? '', $options[1] ?? '', (Json::text($offer['sku'] ?? null) ?: $code) ?: null, $less ? $before : $price, $less ? $price : null,
            self::stock(Json::text($offer['availability'] ?? null)), ctype_digit($pieces) && strlen($pieces) < 7 ? (int) $pieces : null);
    }

    /** @return 'in'|'out'|'unknown' */
    public static function stock(string $said): string
    {
        $word = preg_replace('/[^a-z]/', '', strtolower((string) preg_replace('#^https?://schema\.org/#i', '', $said)));

        return match ($word) {
            'instock', 'instoreonly', 'onlineonly', 'limitedavailability', 'available', 'availablefororder', 'yes', 'active' => 'in',
            'outofstock', 'soldout', 'discontinued', 'unavailable', 'no' => 'out',
            // To be made or to come: nobody has it on the shelf now.
            'preorder', 'presale', 'backorder', 'madetoorder', 'reserved' => 'out',
            default => 'unknown',
        };
    }

    private function money(mixed $value): ?int
    {
        // 690, "690.00", "1,250", and 349.99999999 from a program that counts with fractions.
        // "1.250" is one thing here and another thing in Europe, so it stays unclear.
        return Money::read(is_float($value) ? number_format($value, 2, '.', '') : preg_replace('/^(\d[\d,]*\.\d{2})\d{2,}$/D', '$1', Json::text($value)));
    }

    /** @param array<string, string> $tags */
    private function fromShareTags(Page $page, array $tags, ?string $category): ?Found
    {
        $name = $tags['og:title'] ?? '';
        $price = $this->money($tags['product:price:amount'] ?? $tags['og:price:amount'] ?? null) ?: null;
        if ($name === '' || (! str_contains($tags['og:type'] ?? '', 'product') && $price === null && preg_match(self::LOOKS_RIGHT, $page->url) !== 1)) {
            return null;
        }
        $offer = $this->money($tags['product:sale_price:amount'] ?? null) ?: null;
        $less = $price !== null && $offer !== null && $offer < $price;

        return Found::of($page->url, $name, $tags['og:description'] ?? '', $category, null, null,
            [new Kind(code: ($tags['product:retailer_item_id'] ?? '') ?: null, price: $price, offer: $less ? $offer : null, stock: self::stock($tags['product:availability'] ?? $tags['og:availability'] ?? ''))],
            $this->photosOfTags($page, $tags), Found::oneCurrency($this->currenciesOfTags($tags)));
    }

    /**
     * @param  array<string, string>  $tags
     * @return list<string>
     */
    private function photosOfTags(Page $page, array $tags): array
    {
        $photo = StrangerSite::join($page->url, $tags['og:image'] ?? '');

        return $photo === null ? [] : [$photo];
    }

    /** @return array<string, string> */
    private function tags(Html $html): array
    {
        $tags = [];
        foreach (array_slice($html->tags('meta'), 0, 300) as $tag) {
            $name = strtolower(Html::value($tag, 'property') ?? Html::value($tag, 'name') ?? '');
            if (preg_match('/^(?:og|product):[a-z_:]{1,60}$/D', $name) === 1) {
                $tags[$name] ??= Html::value($tag, 'content') ?? '';
            }
        }

        return $tags;
    }
}
