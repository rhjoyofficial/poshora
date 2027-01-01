<?php

namespace App\Modules\Woo;

use App\Modules\Catalogue\Models\Variant;
use App\Modules\Woo\Models\WooGood;
use App\Modules\Woo\Models\WooShop;
use Illuminate\Support\Facades\DB;

/** Finds which of our sizes was sold there: by the code of the goods, or as a person said. It never guesses by name. */
final class FindGoods
{
    /** So many products without a good answer, and the rest is not asked for in this turn. */
    private const DUMB = 3;

    /** @var array<int, true> */
    private array $dumb = [];

    public function __construct(private readonly WooLine $line) {}

    /**
     * @param  array{product: int, kind: int, name: string, sku: string}  $sold
     *
     * @throws WooFailed
     */
    public function __invoke(WooShop $shop, array $sold): ?WooGood
    {
        // Deleted over there since.
        if ($sold['product'] === 0) {
            return null;
        }
        $at = ['address' => $shop->address, 'product' => $sold['product'], 'kind' => $sold['kind']];
        $good = WooGood::query()->where($at)->first();
        // A person can also have said that it is none of ours.
        if ($good !== null && ($good->variant_id !== null || $good->by_hand)) {
            return $good;
        }
        $ours = $this->byCode($sold['sku']);
        // Asked only when it matters.
        $whole = $ours === null || $sold['kind'] === 0 ? '' : $this->wholeCode($shop, $sold['product']);
        $this->keep($shop, $sold, $sold['kind'] !== 0 && self::isSame($whole ?? $sold['sku'], $sold['sku']) ? null : $ours, []);

        return WooGood::query()->where($at)->firstOrFail();
    }

    /**
     * From their list of goods, where the code of the whole product is known.
     *
     * @param  array{product: int, kind: int, name: string, sku: string}  $sold
     */
    public function listed(WooShop $shop, array $sold, string $whole, ?int $there): void
    {
        $known = WooGood::query()->where(['address' => $shop->address, 'product' => $sold['product'], 'kind' => $sold['kind']])->first();
        $this->keep($shop, $sold, $known !== null && ($known->variant_id !== null || $known->by_hand) ? $known->variant_id : ($sold['kind'] !== 0 && self::isSame($whole, $sold['sku']) ? null : $this->byCode($sold['sku'])), ['there' => $there]);
    }

    /**
     * @param  array{product: int, kind: int, name: string, sku: string}  $sold
     * @param  array<string, int|null>  $more
     */
    private function keep(WooShop $shop, array $sold, ?int $ours, array $more): void
    {
        WooGood::query()->upsert(
            [['address' => $shop->address, 'product' => $sold['product'], 'kind' => $sold['kind'], 'shop_id' => $shop->shop_id, 'name' => $sold['name'], 'sku' => $sold['sku'] ?: null, 'variant_id' => $ours, ...$more]],
            ['shop_id', 'address', 'product', 'kind'],
            // What a person chose in this very moment stays.
            ['name', 'sku', 'updated_at', 'variant_id' => DB::raw('case when woo_goods.by_hand then woo_goods.variant_id else coalesce(woo_goods.variant_id, excluded.variant_id) end'), ...array_keys($more)],
        );
    }

    /** A size without a code of its own shows the code of the whole product. Then it does not say which size it is. */
    private static function isSame(string $whole, string $code): bool
    {
        return mb_strtolower(trim($whole)) === mb_strtolower(trim($code));
    }

    private function byCode(string $code): ?int
    {
        $ours = $code === '' ? null : Variant::query()->where('active', true)->whereRaw('lower(sku) = lower(?)', [$code])->value('id');

        return is_numeric($ours) ? (int) $ours : null;
    }

    /**
     * @return string|null null when the product is gone over there
     *
     * @throws WooFailed
     */
    private function wholeCode(WooShop $shop, int $product): ?string
    {
        if (isset($this->dumb[$product]) || count($this->dumb) >= self::DUMB) {
            throw new WooFailed('silent');
        }
        try {
            $code = $this->line->ask($shop, 'GET', "products/$product", ['_fields' => 'id,sku'])['sku'] ?? '';
        } catch (WooFailed $e) {
            if ($e->why === 'gone') {
                return null;
            }
            $this->dumb[$product] = true;

            throw $e;
        }

        return is_string($code) ? $code : '';
    }
}
