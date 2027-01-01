<?php

namespace App\Modules\Payments\Http;

use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderPayment;
use App\Modules\Payments\Models\PayClaim;
use App\Modules\Payments\Models\PayNumber;
use App\Modules\Payments\Models\PayText;
use Illuminate\Support\Collection;

/**
 * What buyers say they have sent, for the pages of the seller.
 *
 * @phpstan-type Row array{id: int, order: int, how: string, to: string, ours: bool, trx: string, sender: string|null, asked: int, charge: int, came: int|null, phone: int|null, state: string, reason: string|null, by: string|null, itself: bool, over: int, at: string}
 */
final class ClaimBox
{
    /** @return list<Row> */
    public static function of(Order $order): array
    {
        $all = PayClaim::query()->where('order_id', $order->id)->orderBy('id')->get();

        // A "no" is of use until the buyer has said something newer. What came stands among the payments, but not what was too much.
        $over = self::over($all->where('state', 'yes'));

        return self::rows($all->filter(fn (PayClaim $claim) => $claim->state === 'waiting' || isset($over[$claim->id]) || ($claim->state === 'no' && $claim->is($all->last()))), $over);
    }

    /**
     * What came and found no place on the order. Somebody has to send it back, so it stays in sight.
     *
     * @param  Collection<int, PayClaim>  $claims
     * @return array<int, int> poisha by claim
     */
    private static function over(Collection $claims): array
    {
        $taken = $claims->isEmpty() ? collect() : OrderPayment::query()->whereIn('claim_id', $claims->pluck('id'))->pluck('amount', 'claim_id');

        return $claims->mapWithKeys(fn (PayClaim $claim) => [$claim->id => $claim->forOrder((int) $claim->came) - (int) $taken->get($claim->id)])->filter(fn (int $sum) => $sum > 0)->all();
    }

    /**
     * @param  Collection<int, PayClaim>  $claims
     * @param  array<int, int>  $over
     * @return list<Row>
     */
    public static function rows(Collection $claims, array $over = []): array
    {
        $numbers = $claims->isEmpty() ? collect() : PayNumber::query()->pluck('number', 'how');

        $open = $claims->where('state', 'waiting');
        // What a phone of the shop has read about it. If all had agreed, nobody would be asked.
        $texts = $open->isEmpty() ? collect() : PayText::query()->whereIn('trx_key', $open->pluck('trx_key'))->get()->mapWithKeys(fn (PayText $text) => ["$text->how $text->trx_key" => $text->came]);

        return array_values($claims->map(fn (PayClaim $claim) => [
            'id' => $claim->id, 'order' => $claim->order_id, 'how' => $claim->how, 'to' => $claim->sent_to, 'ours' => $numbers->get($claim->how) === $claim->sent_to,
            'trx' => $claim->trx, 'sender' => $claim->sender, 'asked' => $claim->asked, 'charge' => $claim->charge, 'came' => $claim->came, 'phone' => $texts->get("$claim->how $claim->trx_key"),
            'state' => $claim->state, 'reason' => $claim->reason, 'by' => $claim->by_name, 'itself' => $claim->by_itself, 'over' => $over[$claim->id] ?? 0, 'at' => $claim->created_at->toIso8601String(),
        ])->all());
    }
}
