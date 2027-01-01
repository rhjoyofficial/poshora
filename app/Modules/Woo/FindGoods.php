<?php

namespace App\Modules\Woo;

use App\Modules\Catalogue\Models\Variant;
use App\Modules\Woo\Models\WooGood;
use App\Modules\Woo\Models\WooShop;

/** Finds which of our sizes was sold there: by the code of the goods, or as a person said. It never guesses by name. */
final class FindGoods
{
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
        if ($good?->variant_id !== null) {
            return $good;
        }
        WooGood::query()->upsert(
            [[...$at, 'shop_id' => $shop->shop_id, 'name' => $sold['name'], 'sku' => $sold['sku'] ?: null, 'variant_id' => $this->byCode($shop, $sold)]],
            ['shop_id', 'address', 'product', 'kind'], ['name', 'sku', 'variant_id', 'updated_at'],
        );

        return WooGood::query()->where($at)->firstOrFail();
    }

    /**
     * @param  array{product: int, kind: int, name: string, sku: string}  $sold
     *
     * @throws WooFailed
     */
    private function byCode(WooShop $shop, array $sold): ?int
    {
        $ours = $sold['sku'] === '' ? null : Variant::query()->where('active', true)->whereRaw('lower(sku) = lower(?)', [$sold['sku']])->value('id');
        if ($ours === null || $sold['kind'] === 0) {
            return $ours === null ? null : (int) $ours;
        }
        // A size without a code of its own shows the code of the whole product. Then it does not say which size it is.
        try {
            $whole = $this->line->ask($shop, 'GET', "products/{$sold['product']}", ['_fields' => 'id,sku'])['sku'] ?? '';
        } catch (WooFailed $e) {
            return $e->why === 'gone' ? null : throw $e;
        }

        return is_string($whole) && mb_strtolower(trim($whole)) !== mb_strtolower($sold['sku']) ? (int) $ours : null;
    }
}
