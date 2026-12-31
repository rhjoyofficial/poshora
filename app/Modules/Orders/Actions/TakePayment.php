<?php

namespace App\Modules\Orders\Actions;

use App\Modules\Orders\Enums\OrderState;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderPayment;
use App\Modules\Orders\OrderRefused;
use Illuminate\Support\Facades\DB;

/** Money that came before the parcel left, or that was given back. */
final class TakePayment
{
    /**
     * @param  int  $amount  poisha; under zero when it is given back
     * @param  value-of<OrderPayment::WAYS>  $how
     * @param  int|null  $tryId  the payment page it came through
     * @param  int|null  $backId  what was sent back the same way
     * @param  int|null  $claimId  the word of the buyer that it was sent
     *
     * @throws OrderRefused
     */
    public function __invoke(int $orderId, int $amount, string $how, ?string $reference, string $onceKey, ?int $tryId = null, ?int $backId = null, ?int $claimId = null): Order
    {
        return OrderRefused::whenWithCourier(fn () => DB::transaction(function () use ($orderId, $amount, $how, $reference, $onceKey, $tryId, $backId, $claimId): Order {
            $order = Order::query()->lockForUpdate()->findOrFail($orderId);

            // The same form sent twice: the second one finds the line of the first.
            if (OrderPayment::query()->where('once_key', $onceKey)->exists()) {
                return $order;
            }

            $open = in_array($order->state, [OrderState::New, OrderState::Confirmed, OrderState::Packed], true);
            if ($amount === 0 || ($amount > 0 && ! $open) || $order->paid + $amount < 0 || $order->paid + $amount > $order->total) {
                throw new OrderRefused('payment');
            }

            OrderPayment::query()->create([
                'order_id' => $order->id, 'once_key' => $onceKey, 'amount' => $amount, 'how' => $how,
                'reference' => $reference, 'by_name' => History::person(), 'try_id' => $tryId, 'back_id' => $backId, 'claim_id' => $claimId,
            ]);
            History::add($order, $amount > 0 ? 'paid' : 'paid_back');

            return $order->refresh();
        }));
    }
}
