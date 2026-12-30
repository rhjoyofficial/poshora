<?php

namespace App\Modules\Returns\Actions;

use App\Modules\Orders\Actions\History;
use App\Modules\Orders\Models\Order;
use App\Modules\Returns\Models\ReturnRequest;
use App\Modules\Returns\ReturnRefused;
use Illuminate\Support\Facades\DB;

/** The shop says yes or no to a buyer. Once: the buyer may have read it already. */
final class AnswerRequest
{
    /** @throws ReturnRefused */
    public function __invoke(int $orderId, int $requestId, bool $yes, ?string $words): Order
    {
        return DB::transaction(function () use ($orderId, $requestId, $yes, $words): Order {
            $order = Order::query()->lockForUpdate()->findOrFail($orderId);
            $asked = ReturnRequest::query()->where('order_id', $order->id)->lockForUpdate()->findOrFail($requestId);
            if ($asked->state !== 'open') {
                throw new ReturnRefused('answered');
            }
            $asked->update(['state' => $yes ? 'yes' : 'no', 'answer' => $words, 'by_name' => History::person()]);
            History::add($order, $yes ? 'said_yes' : 'said_no');

            return $order;
        });
    }
}
