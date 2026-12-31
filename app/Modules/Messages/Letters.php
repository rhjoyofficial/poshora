<?php

namespace App\Modules\Messages;

use App\Modules\Couriers\Models\Parcel;
use App\Modules\Messages\Enums\News;
use App\Modules\Messages\Models\NoMessage;
use App\Modules\Messages\Models\SentMessage;
use App\Modules\Orders\Advance;
use App\Modules\Orders\BuyerHistory;
use App\Modules\Orders\Models\Order;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Shops\Models\Shop;
use App\Support\Phone;
use Illuminate\Support\Collection;

/** Writes the letters for a number of orders. Nothing is sent here. */
final class Letters
{
    /** Longer than this is a mistake in the text, and it costs money for every buyer. */
    public const MOST_PARTS = 6;

    /**
     * @param  Collection<int, Order>  $orders
     * @param  bool  $byItself  what may have gone counts as told: nobody is there to decide that it goes twice
     * @return Collection<int, Letter>
     */
    public static function for(Collection $orders, News $news, Shop $shop, bool $byItself = false): Collection
    {
        if ($orders->isEmpty()) {
            return new Collection;
        }

        $ids = $orders->pluck('id')->all();
        $phones = array_values($orders->pluck('phone')->unique()->all());
        $text = Wording::all()[$news->value];
        $front = ShopFront::mine();
        $shown = $front->shown('phone');
        $told = SentMessage::query()->whereIn('order_id', $ids)->where('news', $news)->whereIn('state', $byItself ? [...SentMessage::DONE, 'unsure'] : SentMessage::DONE)->pluck('order_id')->flip();
        $stopped = NoMessage::query()->whereIn('phone', $phones)->pluck('phone')->flip();
        $codes = str_contains($text, '{code}') ? Parcel::query()->whereIn('order_id', $ids)->where('state', 'booked')->whereNotNull('code')->pluck('code', 'order_id') : new Collection;
        $history = $news === News::Ask ? BuyerHistory::of($phones) : [];

        return $orders->map(function (Order $order) use ($news, $shop, $text, $front, $shown, $told, $stopped, $codes, $history): Letter {
            $due = $news === News::Ask ? Advance::due($order, $front, $history[$order->phone]) : 0;
            [$filled, $wrong] = Wording::fill($text, $news, $order, $shop, $due, $codes->get($order->id), $shown === null ? null : Phone::local($shown));
            $size = Parts::of($filled);

            return new Letter($order, $filled, $size, match (true) {
                ! in_array($order->state, $news->states(), true), $news === News::Ask && $due === 0 => 'step',
                $told->has($order->id) => 'told',
                $stopped->has($order->phone) => 'stopped',
                $wrong !== null => $wrong,
                $size->parts > self::MOST_PARTS => 'long',
                default => null,
            }, $due);
        });
    }
}
