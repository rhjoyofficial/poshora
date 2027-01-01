<?php

namespace App\Modules\Payments\Actions;

use App\Modules\Orders\Actions\TakePayment;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderPayment;
use App\Modules\Orders\OrderRefused;
use App\Modules\Payments\Models\PayClaim;
use App\Modules\Payments\PayRefused;
use Illuminate\Support\Facades\DB;

/** Somebody of the shop writes down money that came or went. */
final class WriteByHand
{
    public function __construct(private readonly TakePayment $take, private readonly DecideClaim $decide) {}

    /**
     * @param  int  $amount  poisha; under zero when it is given back
     * @param  value-of<OrderPayment::WAYS>  $how
     * @param  bool  $again  the number stands at another payment as well, and that is meant so
     *
     * @throws OrderRefused
     */
    public function __invoke(int $orderId, int $amount, string $how, ?string $reference, string $onceKey, bool $again): Order
    {
        return DB::transaction(function () use ($orderId, $amount, $how, $reference, $onceKey, $again): Order {
            $order = ($this->take)($orderId, $amount, $how, $reference, $onceKey, again: $again);
            if ($amount > 0 && $reference !== null) {
                // The buyer has told of the same money. Now there is nothing left to look for.
                $told = PayClaim::waiting()->where('order_id', $orderId)->whereRaw('trx_stands(trx_key, ?)', [$reference])->value('id');
                try {
                    $told === null ?: $this->decide->no((int) $told, 'written');
                } catch (PayRefused) {
                    // Somebody has answered it in the same moment.
                }
            }

            return $order->refresh();
        });
    }

    /** The order where this number stands already, or null when it is one of another shop. */
    public static function standsAt(string $reference): ?Order
    {
        $id = OrderPayment::query()->whereNull('claim_id')->whereNull('try_id')->where('amount', '>', 0)->whereNotNull('reference')
            ->whereRaw('exists (select from unnest(trx_numbers(?)) n where position(n in reference_plain) > 0 and trx_stands(n, reference))', [$reference])->orderByDesc('id')->value('order_id');

        return $id === null ? null : Order::withBinned()->find((int) $id);
    }

    /** Whether somebody has said that they sent the money with this number back to the buyer. */
    public static function wentBack(string $reference): bool
    {
        return PayClaim::query()->where('reason', 'went_back')->whereRaw('trx_stands(trx_key, ?)', [$reference])->exists();
    }
}
