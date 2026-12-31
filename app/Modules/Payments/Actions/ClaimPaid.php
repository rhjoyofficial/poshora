<?php

namespace App\Modules\Payments\Actions;

use App\Modules\Orders\Actions\History;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Jobs\MatchText;
use App\Modules\Payments\Models\PayClaim;
use App\Modules\Payments\Models\PayNumber;
use App\Modules\Payments\Models\PayPhone;
use App\Modules\Payments\PayRefused;
use App\Modules\Payments\Taking;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/** The buyer says: I have sent it, this is the number of the transaction. */
final class ClaimPaid
{
    /** So many times for one order. Whoever needs more should call the shop. */
    private const MOST = 10;

    /** @throws PayRefused */
    public function __invoke(int $orderId, string $how, string $sentTo, int $amount, int $charge, string $trx, ?string $sender, string $onceKey): PayClaim
    {
        try {
            return DB::transaction(function () use ($orderId, $how, $sentTo, $amount, $charge, $trx, $sender, $onceKey): PayClaim {
                $order = Order::query()->lockForUpdate()->find($orderId);
                $same = PayClaim::query()->where('once_key', $onceKey)->where('order_id', $orderId)->first();
                if ($same !== null) {
                    return $same;
                }
                $why = Taking::not($order, $amount);
                if ($order === null || $why !== null) {
                    throw new PayRefused($why ?? 'closed');
                }
                // The number may have changed while the buyer was in the app. What was sent there still counts, if it was ours.
                $number = PayNumber::query()->where('how', $how)->first();
                if ($number === null) {
                    throw new PayRefused('off');
                }
                if (PayClaim::query()->where('order_id', $orderId)->count() >= self::MOST) {
                    throw new PayRefused('many');
                }
                $claim = PayClaim::query()->create(['order_id' => $orderId, 'once_key' => $onceKey, 'how' => $how, 'sent_to' => $sentTo, 'trx' => $trx, 'sender' => $sender, 'asked' => $amount, 'charge' => $charge]);
                History::add($order, 'claimed');
                // The message may be on the phone already.
                PayPhone::working()->exists() && MatchText::dispatch($claim->shop_id, $how, $trx);

                return $claim;
            });
        } catch (UniqueConstraintViolationException) {
            throw new PayRefused('used');
        }
    }
}
