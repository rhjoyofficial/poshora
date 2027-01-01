<?php

namespace App\Modules\Orders\Actions;

use App\Modules\Orders\Advance;
use App\Modules\Orders\BuyerHistory;
use App\Modules\Orders\Enums\OrderState;
use App\Modules\Orders\Models\Coupon;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\OrderRefused;
use App\Modules\Payments\Taking;
use App\Modules\Plans\Room;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Stock\StockBook;
use App\Modules\Stock\StockRefused;
use Illuminate\Support\Facades\DB;

/** One step in the life of an order, together with what it does to the stock. */
final class MoveOrder
{
    public function __construct(private readonly StockBook $stock) {}

    /**
     * @param  int  $seen  the version the person had on the page
     * @param  bool  $withoutAdvance  somebody decided to confirm although the rule asks for money first
     *
     * @throws OrderRefused
     */
    public function __invoke(int $orderId, OrderState $to, int $seen, bool $withoutAdvance = false, ?string $note = null): Order
    {
        // Two orders with the same goods can meet in the stock book. If they block
        // each other, the database stops one of them and it is tried again.
        return OrderRefused::whenWithCourier(fn () => DB::transaction(function () use ($orderId, $to, $seen, $withoutAdvance, $note): Order {
            $order = Order::query()->with('lines')->lockForUpdate()->findOrFail($orderId);

            if ($order->version !== $seen) {
                throw new OrderRefused('old_page');
            }
            $from = $order->state;
            if (! in_array($to, $from->next(), true)) {
                throw new OrderRefused('step');
            }

            // It takes a place in the plan, as a new one does.
            if ($from === OrderState::Cancelled && Room::shut()) {
                throw new OrderRefused('plan');
            }

            if ($order->came_back !== null && $to === OrderState::Returned) {
                throw new OrderRefused('part');
            }

            // The rider is told what to collect. A courier waits for this by a rule of the database; the shop's own rider does here.
            if ($to === OrderState::Sent && $from === OrderState::Packed && Taking::isBeingLookedAt($order)) {
                throw new OrderRefused('claim');
            }

            $skipped = $to === OrderState::Confirmed && $from === OrderState::New && $this->advanceIsDue($order);
            if ($skipped && ! $withoutAdvance) {
                throw new OrderRefused('advance');
            }

            try {
                $this->shelf($order, $from, $to);
            } catch (StockRefused $e) {
                throw new OrderRefused('short', $e->variantId);
            }
            $this->coupon($order, $to);

            $order->update(['state' => $to]);
            History::add($order, $skipped ? 'no_advance' : $from->step($to), $note);

            return $order->refresh();
        }, 3));
    }

    private function shelf(Order $order, OrderState $from, OrderState $to): void
    {
        $ref = ['order', $order->id];

        match (true) {
            $from === OrderState::New && $to === OrderState::Confirmed => $this->stock->hold($ref, $order->pieces()),
            $to === OrderState::Cancelled => $this->stock->release($ref),
            $from === OrderState::Packed && $to === OrderState::Sent => $this->stock->sell($ref),
            // Goods that came back go on the shelf only after somebody has looked at them.
            default => null,
        };
    }

    /** A cancelled order gives its use of the coupon back. */
    private function coupon(Order $order, OrderState $to): void
    {
        if ($order->coupon_id === null) {
            return;
        }
        if ($to === OrderState::Cancelled) {
            Coupon::query()->whereKey($order->coupon_id)->where('used', '>', 0)->decrement('used');
        }
        if ($to === OrderState::New && Coupon::query()->usable()->whereKey($order->coupon_id)->increment('used') !== 1) {
            throw new OrderRefused('coupon');
        }
    }

    private function advanceIsDue(Order $order): bool
    {
        return Advance::due($order, ShopFront::mine(), BuyerHistory::of([$order->phone])[$order->phone]) > 0;
    }
}
