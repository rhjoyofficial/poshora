<?php

namespace App\Modules\Reviews;

use App\Modules\Catalogue\Claims;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\Variant;
use App\Modules\Couriers\Enums\Phase;
use App\Modules\Couriers\Models\Parcel;
use App\Modules\Orders\Enums\OrderState;
use App\Modules\Orders\Models\Order;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** A buyer writes about something of a parcel that arrived. */
final class WriteReview
{
    /** Long enough to have worn a thing, short enough to remember it. */
    public const DAYS = 90;

    /** @return Collection<int, Product> what stayed with the buyer and has no review yet, by product id */
    public static function open(Order $order): Collection
    {
        if ($order->state !== OrderState::Delivered || $order->delivered_at === null || $order->delivered_at->copy()->addDays(self::DAYS)->isPast()) {
            return new Collection;
        }
        // An order that the shop wrote itself, here or on its other site, needs the word of a courier that it arrived. A code that a person typed is no word.
        if (in_array($order->source, ['hand', 'message', 'woo'], true) && ! Parcel::query()->where('order_id', $order->id)->where('state', 'booked')->whereNotNull('account_id')->whereNotNull('outside_id')->whereNotNull('said_at')->whereIn('phase', [Phase::Delivered, Phase::Part])->exists()) {
            return new Collection;
        }
        $kept = array_keys(array_filter($order->kept()));

        return Product::query()->whereIn('id', Variant::query()->whereKey($kept)->select('product_id'))
            ->whereNotIn('id', Review::query()->where('order_id', $order->id)->select('product_id'))->orderBy('id')->get()->keyBy('id');
    }

    /** @param list<string> $photos */
    public function __invoke(Order $order, Product $product, int $stars, string $name, ?string $words, array $photos): ?Review
    {
        try {
            return DB::transaction(fn () => Review::query()->create([
                'order_id' => $order->id, 'product_id' => $product->id, 'stars' => $stars, 'name' => $name, 'words' => $words, 'photos' => $photos,
                'state' => Claims::in($name, $words) === [] ? 'shown' : 'held',
            ])->refresh());
        } catch (UniqueConstraintViolationException) {
            // The same form sent twice.
            return null;
        }
    }
}
