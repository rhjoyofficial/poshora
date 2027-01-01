<?php

namespace App\Modules\Woo;

use App\Modules\Woo\Models\WooShop;
use App\Support\SiteFailed;
use App\Support\StrangerSite;

/** Speaks with the WooCommerce shop of a seller. */
final class WooLine
{
    private ?float $end = null;

    private ?int $total = null;

    public function __construct(private readonly StrangerSite $site, private readonly PracticeWoo $practice) {}

    /** From then on nothing more is asked. */
    public function until(float $end): self
    {
        $this->end = $end;
        $this->site->until($end);

        return $this;
    }

    /**
     * Whether the time is over. Then no answer says nothing about what was asked.
     *
     * @phpstan-impure
     */
    public function isLate(): bool
    {
        return $this->end !== null && microtime(true) > $this->end - 1;
    }

    /** How many there are of what was asked for last, if their site said so. */
    public function total(): ?int
    {
        return $this->total;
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
        $this->total = null;
        if (PracticeWoo::is($shop->address)) {
            return $this->practice->answer($shop, $method, $path, $query, $body) ?? throw new WooFailed('gone');
        }
        $keys = $shop->keys ?? throw new WooFailed('refused');
        try {
            $page = $this->site->send($method, "$shop->address/wp-json/wc/v3/$path".($query === [] ? '' : '?'.http_build_query($query)), $keys['key'], $keys['secret'], $body);
        } catch (SiteFailed $e) {
            throw new WooFailed(in_array($e->why, ['address', 'unknown', 'jumps'], true) ? 'gone' : 'silent');
        }
        $this->total = $page->total;
        $said = json_decode($page->body, true, 64);

        return match (true) {
            in_array($page->status, [401, 403], true) => throw new WooFailed('refused'),
            $page->status === 404 => throw new WooFailed('gone'),
            in_array($page->status, [200, 201], true) && is_array($said) => self::asked($said, $query),
            default => throw new WooFailed('silent'),
        };
    }

    /**
     * Their site can send more than was asked for. The rest is left.
     *
     * @param  array<mixed>  $said
     * @param  array<string, string|int>  $query
     * @return array<mixed>
     */
    private static function asked(array $said, array $query): array
    {
        return isset($query['per_page']) ? array_slice(array_values($said), 0, (int) $query['per_page']) : $said;
    }
}
