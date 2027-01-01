<?php

namespace App\Modules\Woo\Jobs;

use App\Modules\Shops\Models\Shop;
use App\Modules\Woo\FindGoods;
use App\Modules\Woo\Models\WooGood;
use App\Modules\Woo\Models\WooShop;
use App\Modules\Woo\WooFailed;
use App\Modules\Woo\WooLine;
use App\Support\Tenancy\Tenant;
use App\Support\Words;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Reads a few goods of the WooCommerce shop, and then hands on to the next few. Once a day, and when the seller asks. */
final class ReadWooGoods implements ShouldQueue
{
    use Queueable;

    private const PAGE = 10;

    private const MOST_PAGES = 400;

    private const MOST_SIZES = 100;

    private const MOST_GOODS = 20_000;

    /** So many products of a page may give no good answer before it is their whole site. */
    private const BAD = 3;

    public int $tries = 3;

    public int $timeout = 110;

    public function __construct(public readonly int $shopId, public readonly int $wooId, public readonly int $page = 1) {}

    public function handle(Tenant $tenant, WooLine $line, FindGoods $find): void
    {
        // Switched off for all: also what was waiting already goes nowhere.
        $shop = WooShop::isOffered() ? Shop::query()->find($this->shopId) : null;
        $shop === null || $tenant->run($shop, function () use ($line, $find): void {
            $woo = WooShop::query()->whereKey($this->wooId)->where('state', 'on')->first();
            if ($woo === null) {
                return;
            }
            $line->until(microtime(true) + 90);
            try {
                $goods = $line->ask($woo, 'GET', 'products', ['per_page' => self::PAGE, 'page' => $this->page, 'orderby' => 'id', 'order' => 'asc', '_fields' => 'id,name,type,sku,manage_stock,stock_quantity']);
                $bad = 0;
                foreach ($goods as $one) {
                    try {
                        is_array($one) && $this->keep($woo, $one, $line, $find);
                    } catch (WooFailed $e) {
                        // One product that they can not show does not keep the seller from the others.
                        ++$bad < self::BAD || throw $e;
                    }
                }
            } catch (WooFailed $e) {
                // What this page would have said is said tomorrow.
                $this->job !== null && $this->attempts() < $this->tries && $this->release(60);

                return;
            }
            if (count($goods) < self::PAGE || $this->page >= self::MOST_PAGES || WooGood::query()->count() >= self::MOST_GOODS) {
                WooShop::query()->whereKey($woo->id)->update(['listed_at' => now()]);
            } else {
                self::dispatch($this->shopId, $this->wooId, $this->page + 1);
            }
        });
    }

    /**
     * @param  array<mixed>  $one
     *
     * @throws WooFailed
     */
    private function keep(WooShop $woo, array $one, WooLine $line, FindGoods $find): void
    {
        $id = $one['id'] ?? null;
        if (! is_int($id) || $id < 1) {
            return;
        }
        $name = self::text($one['name'] ?? null);
        $code = self::text($one['sku'] ?? null, 100);
        $type = $one['type'] ?? null;
        if ($type === 'variable') {
            foreach ($line->ask($woo, 'GET', "products/$id/variations", ['per_page' => self::MOST_SIZES, '_fields' => 'id,sku,attributes,manage_stock,stock_quantity']) as $size) {
                if (is_array($size) && is_int($size['id'] ?? null) && $size['id'] > 0) {
                    $options = array_filter(array_map(fn (mixed $of) => is_array($of) ? self::text($of['option'] ?? null, 60) : '', is_array($size['attributes'] ?? null) ? array_values($size['attributes']) : []));
                    $find->listed($woo, ['product' => $id, 'kind' => $size['id'], 'name' => Words::cut(implode(', ', [$name, ...$options]), 200), 'sku' => self::text($size['sku'] ?? null, 100)], $code, self::number($size));
                }
            }
        } elseif (! in_array($type, ['grouped', 'external'], true)) {
            $find->listed($woo, ['product' => $id, 'kind' => 0, 'name' => $name, 'sku' => $code], '', self::number($one));
        }
    }

    /** @param array<mixed> $one */
    private static function number(array $one): ?int
    {
        $number = $one['stock_quantity'] ?? null;

        return ($one['manage_stock'] ?? null) === true && is_numeric($number) && abs((float) $number) < 1_000_000_000 ? (int) $number : null;
    }

    private static function text(mixed $value, int $most = 200): string
    {
        return is_string($value) ? Words::fromHtml($value, $most) : '';
    }
}
