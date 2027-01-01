<?php

namespace App\Modules\Payments\Http;

use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderPayment;
use App\Modules\Payments\Models\PayAccount;
use App\Modules\Payments\Models\PayClaim;
use App\Modules\Payments\Models\PayNumber;
use App\Modules\Payments\Models\PayTry;
use App\Modules\Payments\Taking;
use Illuminate\Support\Str;

/** What the page of an order says about paying ahead. */
final class BuyerPay
{
    /** So long after it a try that failed is still news. */
    private const NEWS = 60;

    /**
     * The sums that may be paid now: what the shop asked for, and all of it.
     *
     * @return array{asked?: int, all?: int} poisha
     */
    public static function sums(Order $order): array
    {
        $all = $order->toCollect();
        if (Taking::not($order, $all) !== null || (! self::byPage() && PayNumber::open()->doesntExist())) {
            return [];
        }
        $asked = $order->asked_advance - $order->paid;

        return $asked >= Taking::LEAST && $asked < $all ? ['asked' => $asked, 'all' => $all] : ['all' => $all];
    }

    /** What the shop wants to have before it sends the parcel, and the buyer can pay now. */
    public static function due(Order $order): int
    {
        $due = min($order->asked_advance - $order->paid, $order->toCollect());

        return $due >= Taking::LEAST && self::sums($order) !== [] ? $due : 0;
    }

    /** Whether the shop has the payment page of bKash. */
    private static function byPage(): bool
    {
        return PayAccount::current()->where('state', 'ready')->exists();
    }

    /**
     * What became of the money the buyer says was sent. "Nothing came" stays until there is a newer word.
     *
     * @return array{said: 'waiting'|'yes'|'written'|'not_come'|'went_back', amount: int, trx: string, how: string}|null
     */
    private static function claim(Order $order): ?array
    {
        $last = PayClaim::query()->where('order_id', $order->id)->orderByDesc('id')->first();
        $said = match (true) {
            $last === null => null,
            $last->state === 'waiting' => 'waiting',
            $last->reason === 'not_come' => $order->toCollect() > 0 ? 'not_come' : null,
            $last->decided_at?->lt(now()->subDay()) === true => null,
            $last->reason === 'went_back' => 'went_back',
            // Given back since, or written down and taken out again: then "received" would not be true any more.
            $order->paid < 1 || OrderPayment::query()->where('order_id', $order->id)->where('amount', '<', 0)->where('created_at', '>=', $last->decided_at)->exists() => null,
            default => $last->reason === 'written' ? 'written' : 'yes',
        };

        return $said === null || $last === null ? null : ['said' => $said, 'amount' => $last->came ?? $last->asked + $last->charge,
            // Enough to know it again. Whoever else sees this page gets no number that could be given for another order.
            'trx' => substr($last->trx, -4), 'how' => $last->how];
    }

    /**
     * @param  string  $refused  why the last press on the button came back
     * @return array{sums: array{asked?: int, all?: int}, due: int, once: array<string, string>, said: string|null, sure: bool, rider: bool, amount: int, page: bool, ways: list<string>, claim: array{said: string, amount: int, trx: string, how: string}|null}|null
     */
    public static function of(Order $order, string $refused): ?array
    {
        $sums = self::sums($order);
        $claim = self::claim($order);
        $last = PayTry::query()->where('order_id', $order->id)->where(fn ($some) => $some
            ->whereIn('state', ['paying', 'unsure'])->orWhere(fn ($one) => $one->where('state', 'paid')->whereNull('placed_at')->whereNull('settled_at'))
            ->orWhere('created_at', '>', now()->subMinutes(self::NEWS)))
            // One that nobody is sure about is more important than a newer one.
            ->orderByRaw("state in ('paying','unsure') desc, state = 'paid' desc, id desc")->first();
        $gone = $last?->state === 'paid' ? (int) $last->backs()->where('state', 'done')->sum('amount') : 0;
        $back = $last !== null && $gone > 0 && $gone >= $last->amount;

        $said = match (true) {
            $last?->state === 'paying', $last?->state === 'unsure' => $last->next_ask_at === null && $last->state === 'unsure' ? 'person' : 'asking',
            $back => 'back',
            // The shop has settled it with the buyer. Nothing is left to say here.
            $last?->settled_at !== null => null,
            $last?->state === 'paid' => $last->placed_at === null ? 'no_place' : 'paid',
            // Too late for money that may be gone already.
            $refused === 'call' => 'call',
            in_array($refused, ['changed', 'many', 'away', 'off', 'open', 'parcel', 'closed', 'amount'], true) => in_array($refused, ['away', 'many', 'off'], true) ? $refused : 'changed',
            $last?->reason === 'left' => 'left',
            $last?->state === 'failed' => in_array($last->reason, ['refused', 'person'], true) ? 'refused' : (in_array($last->reason, ['away', 'busy', 'keys'], true) ? 'away' : 'changed'),
            default => null,
        };

        return $sums === [] && $said === null && $claim === null ? null : ['sums' => $sums, 'due' => $due = $sums === [] ? 0 : self::due($order), 'once' => array_map(fn () => (string) Str::uuid(), $sums), 'said' => $said, 'sure' => ! in_array($said, ['asking', 'person'], true),
            // What the rider gets is not known before this is settled.
            'rider' => ! in_array($said, ['asking', 'person', 'no_place'], true) && ($claim['said'] ?? '') !== 'waiting' && ($due === 0 || $due < $order->toCollect()),
            'page' => self::byPage(), 'ways' => $sums === [] ? [] : array_values(PayNumber::open()->pluck('how')->all()), 'claim' => $claim, 'amount' => $last === null ? 0 : ($back ? $last->amount : $last->amount - $gone)];
    }
}
