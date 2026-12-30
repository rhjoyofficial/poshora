<?php

namespace App\Modules\Orders\Actions;

use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\Tag;
use App\Modules\Shopfront\Models\ShopFront;
use App\Support\Words;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Gives an order exactly these tags. A word that is new becomes a tag of the shop. */
final class TagOrder
{
    public const MOST = 10;

    /** @param list<string> $names */
    public function __invoke(int $orderId, array $names): void
    {
        DB::transaction(function () use ($orderId, $names): void {
            $order = Order::query()->lockForUpdate()->findOrFail($orderId);
            $order->tags()->sync($this->ids('order', $names));
        });
    }

    /**
     * @param  'order'|'product'  $kind
     * @param  list<string>  $names
     * @return list<int>
     */
    private function ids(string $kind, array $names): array
    {
        $wanted = [];
        foreach ($names as $name) {
            $name = Words::cut($name, Tag::LONGEST);
            $name === '' || $wanted[mb_strtolower($name)] ??= $name;
        }
        if ($wanted === []) {
            return [];
        }

        // One at a time for a shop, so the same new word does not come twice and nobody slips past the most.
        ShopFront::query()->lockForUpdate()->firstOrFail();
        $have = Tag::query()->where('kind', $kind)->get(['id', 'name'])->keyBy(fn (Tag $tag) => mb_strtolower($tag->name));
        $new = array_diff_key($wanted, $have->all());
        if ($have->count() + count($new) > Tag::MOST) {
            throw ValidationException::withMessages(['names' => __('orders.tags_most', ['most' => Tag::MOST])]);
        }
        foreach ($new as $low => $name) {
            $have->put($low, Tag::query()->create(['kind' => $kind, 'name' => $name]));
        }

        return array_map(fn (int|string $low) => $have->get((string) $low)->id ?? 0, array_keys($wanted));
    }
}
