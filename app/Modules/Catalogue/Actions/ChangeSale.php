<?php

namespace App\Modules\Catalogue\Actions;

use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\Variant;
use App\Support\Audit\AuditLog;

/** Prices of some sizes, and whether a product stands in the shop. The rest of it stays as it is. */
final class ChangeSale
{
    public function __construct(private readonly AuditLog $audit) {}

    /**
     * @param  Product  $product  locked by the caller
     * @param  list<array{Variant, array<string, int|null>}>  $prices  a size and its new price, offer_price or both
     */
    public function __invoke(Product $product, array $prices, ?bool $show): void
    {
        foreach ($prices as [$size, $new]) {
            $before = $size->only('price', 'offer_price');
            $size->fill($new)->save();
            $this->audit->write('product.price_changed', $size, $before, [...$size->only('price', 'offer_price'), 'name' => trim("$product->name {$size->label()}")]);
        }

        if ($show !== null) {
            $before = $product->status;
            $product->status = $show ? 'live' : 'draft';
            $this->audit->write('product.status_changed', $product, ['status' => $before], ['name' => $product->name, 'status' => $product->status]);
        }

        // A form that was opened before this must not write the old price back.
        $product->version++;
        $product->save();
    }
}
