<?php

namespace App\Modules\Payments\Http;

use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Models\PayAccount;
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
        if (PayAccount::current()->where('state', 'ready')->doesntExist() || Taking::not($order, $all) !== null) {
            return [];
        }
        $asked = $order->asked_advance - $order->paid;

        return $asked >= Taking::LEAST && $asked < $all ? ['asked' => $asked, 'all' => $all] : ['all' => $all];
    }

    /**
     * @param  string  $refused  why the last press on the button came back
     * @return array{sums: array{asked?: int, all?: int}, once: array<string, string>, said: string|null, sure: bool, rider: bool, amount: int}|null
     */
    public static function of(Order $order, string $refused): ?array
    {
        $sums = self::sums($order);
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
            in_array($refused, ['changed', 'many', 'away', 'off', 'open', 'parcel', 'closed', 'amount'], true) => in_array($refused, ['away', 'many', 'off'], true) ? $refused : 'changed',
            $last?->reason === 'left' => 'left',
            $last?->state === 'failed' => in_array($last->reason, ['refused', 'person'], true) ? 'refused' : (in_array($last->reason, ['away', 'busy', 'keys'], true) ? 'away' : 'changed'),
            default => null,
        };

        return $sums === [] && $said === null ? null : ['sums' => $sums, 'once' => array_map(fn () => (string) Str::uuid(), $sums), 'said' => $said, 'sure' => ! in_array($said, ['asking', 'person'], true),
            // What the rider gets is not known before this is settled.
            'rider' => ! in_array($said, ['asking', 'person', 'no_place'], true), 'amount' => $last === null ? 0 : ($back ? $last->amount : $last->amount - $gone)];
    }
}
