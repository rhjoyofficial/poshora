<?php

namespace App\Modules\Woo;

use App\Modules\Woo\Models\WooShop;
use App\Support\SiteFailed;
use App\Support\StrangerSite;

/** Speaks with the WooCommerce shop of a seller. */
final class WooLine
{
    public function __construct(private readonly StrangerSite $site) {}

    /** From then on nothing more is asked. */
    public function until(float $end): self
    {
        $this->site->until($end);

        return $this;
    }

    /**
     * @param  'GET'|'POST'|'PUT'|'DELETE'  $method
     * @param  array<string, string|int>  $query
     * @param  array<string, mixed>|null  $body
     * @return array<mixed>
     *
     * @throws WooFailed
     */
    public function ask(WooShop $shop, string $method, string $path, array $query = [], ?array $body = null): array
    {
        $keys = $shop->keys ?? throw new WooFailed('refused');
        try {
            $page = $this->site->send($method, "$shop->address/wp-json/wc/v3/$path".($query === [] ? '' : '?'.http_build_query($query)), $keys['key'], $keys['secret'], $body);
        } catch (SiteFailed $e) {
            throw new WooFailed(in_array($e->why, ['address', 'unknown', 'jumps'], true) ? 'gone' : 'silent');
        }
        $said = json_decode($page->body, true, 64);

        return match (true) {
            in_array($page->status, [401, 403], true) => throw new WooFailed('refused'),
            $page->status === 404 => throw new WooFailed('gone'),
            in_array($page->status, [200, 201], true) && is_array($said) => $said,
            default => throw new WooFailed('silent'),
        };
    }
}
