<?php

namespace App\Modules\Returns\Actions;

use App\Modules\Orders\Actions\History;
use App\Modules\Orders\Enums\OrderState;
use App\Modules\Orders\Models\Order;
use App\Modules\Returns\Models\ReturnRequest;
use App\Modules\Returns\PrivatePhotos;
use App\Modules\Returns\ReturnRefused;
use App\Modules\Shopfront\Models\ShopFront;
use Illuminate\Support\Facades\DB;

/** A buyer asks, from the page of the order. No money and no goods move by this. */
final class AskReturn
{
    /** So often for one order, answers included. */
    public const MOST = 3;

    /**
     * @param  array<int, int>  $pieces  by variant id
     * @param  list<string>  $photos
     *
     * @throws ReturnRefused
     */
    public function __invoke(int $orderId, string $kind, string $reason, ?string $words, array $pieces, array $photos = []): ReturnRequest
    {
        return DB::transaction(function () use ($orderId, $kind, $reason, $words, $pieces, $photos): ReturnRequest {
            $order = Order::query()->with('lines')->lockForUpdate()->findOrFail($orderId);
            if (! self::may($order, ShopFront::mine())) {
                throw new ReturnRefused('step');
            }
            $sold = $order->pieces();
            if ($pieces === [] || array_filter($pieces, fn (int $count, int $id) => $count < 1 || $count > ($sold[$id] ?? 0), ARRAY_FILTER_USE_BOTH) !== []) {
                throw new ReturnRefused('pieces');
            }

            $made = ReturnRequest::query()->create(['order_id' => $order->id, 'kind' => $kind, 'reason' => $reason, 'words' => $words, 'pieces' => $pieces]);
            PrivatePhotos::write($photos, $order->id, $made->id);
            History::add($order, $kind === 'return' ? 'wants_return' : 'wants_exchange');

            return $made;
        }, 3);
    }

    /** The day of delivery does not count, and the last day counts to its end in Bangladesh. */
    public static function may(Order $order, ShopFront $front): bool
    {
        return $order->state === OrderState::Delivered && $order->delivered_at !== null && $front->return_days > 0
            && now()->lte($order->delivered_at->copy()->setTimezone('Asia/Dhaka')->addDays($front->return_days)->endOfDay())
            && ReturnRequest::query()->where('order_id', $order->id)->where('state', 'open')->doesntExist()
            && ReturnRequest::query()->where('order_id', $order->id)->count() < self::MOST;
    }
}
