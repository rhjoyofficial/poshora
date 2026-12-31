<?php

namespace App\Modules\Returns\Actions;

use App\Modules\Orders\Actions\History;
use App\Modules\Orders\Models\Order;
use App\Modules\Returns\Models\ReturnCheck;
use App\Modules\Returns\PrivatePhotos;
use App\Modules\Returns\ReturnRefused;
use App\Modules\Stock\Enums\Kind;
use App\Modules\Stock\Models\Move;
use App\Modules\Stock\StockBook;
use App\Modules\Stock\StockRefused;
use Illuminate\Support\Facades\DB;

/**
 * Somebody opened the parcel that came back. Good pieces go on the shelf. The others come
 * back into the book and leave it at once as damaged or lost, so the loss is seen in the
 * month and nobody can buy them.
 */
final class CheckReturn
{
    public function __construct(private readonly StockBook $stock) {}

    /**
     * @param  array<int, array{good: int, damaged: int, missing: int, wrong: int}>  $found  by variant id, for every size that came back
     * @param  list<string>  $photos
     *
     * @throws ReturnRefused
     */
    public function __invoke(int $orderId, array $found, ?string $note = null, array $photos = []): Order
    {
        ksort($found);

        return DB::transaction(function () use ($orderId, $found, $note, $photos): Order {
            $order = Order::query()->with('lines')->lockForUpdate()->findOrFail($orderId);
            if (ReturnCheck::query()->where('order_id', $order->id)->exists()) {
                throw new ReturnRefused('done');
            }
            $back = $order->returned();
            if ($back === []) {
                throw new ReturnRefused('step');
            }
            if (array_diff_key($back, $found) !== [] || array_diff_key($found, $back) !== []) {
                throw new ReturnRefused('pieces');
            }

            $worth = $this->worth($order->id);
            foreach ($found as $id => $said) {
                if (min($said) < 0 || array_sum($said) !== $back[$id]) {
                    throw new ReturnRefused('pieces', $id);
                }
                ReturnCheck::query()->create(['order_id' => $order->id, 'variant_id' => $id, ...$said, 'note' => $note, 'by_name' => History::person()]);
                // A part of the pieces takes that part of the worth along, as the profit counts it too.
                $all = $worth[$id] ?? null;
                $this->book($order->id, $id, $back[$id], $said, $all === null ? null : intdiv($all * $back[$id], $order->pieces()[$id]));
            }
            PrivatePhotos::write($photos, $order->id);
            $bad = array_sum(array_map(fn (array $said) => array_sum($said) - $said['good'], $found));
            History::add($order, $bad === 0 ? 'checked' : 'checked_bad', $note);

            return $order;
        }, 3);
    }

    /** @param array{good: int, damaged: int, missing: int, wrong: int} $said */
    private function book(int $orderId, int $id, int $pieces, array $said, ?int $worth): void
    {
        $ref = ['order', $orderId];
        try {
            $this->stock->move($id, Kind::Returned, $pieces, ref: $ref, totalCost: $worth);
            if ($said['damaged'] > 0) {
                $this->stock->move($id, Kind::Damaged, -$said['damaged'], ref: $ref);
            }
            if ($said['missing'] + $said['wrong'] > 0) {
                $this->stock->move($id, Kind::Lost, -$said['missing'] - $said['wrong'], ref: $ref);
            }
        } catch (StockRefused) {
            throw new ReturnRefused('short', $id);
        }
    }

    /** @return array<int, int|null> what all pieces of a size were worth when they left; null when that is not known */
    private function worth(int $orderId): array
    {
        return Move::query()->toBase()->where(['ref_type' => 'order', 'ref_id' => $orderId, 'kind' => Kind::Sold->value])->groupBy('variant_id')
            ->selectRaw('variant_id, case when bool_or(worth is null) then null else sum(round(-change * worth)) end as worth')->pluck('worth', 'variant_id')
            ->map(fn ($worth) => $worth === null ? null : (int) $worth)->all();
    }
}
