<?php

namespace App\Modules\Payments\Http;

use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Actions\GiveBack;
use App\Modules\Payments\Models\PayBack;
use App\Modules\Payments\Models\PayTry;
use App\Modules\Shops\Enums\Permission;
use App\Modules\Shops\Models\Member;

/** The payments of one order, for the page of the seller. */
final class PayBox
{
    /** @return list<array{id: int, amount: int, state: string, why: string|null, trx: string|null, at: string, asks: bool, may_back: int, backs: list<array{id: int, amount: int, state: string, trx: string|null, by: string|null, at: string, asks: bool}>}> */
    public static function of(Order $order, Member $member): array
    {
        $all = PayTry::query()->with(['account', 'backs'])->where('order_id', $order->id)->orderBy('id')->get();
        // Pages that were opened and left say nothing. The last one that failed does, while nothing newer is there.
        $last = $all->last();
        $shown = $all->filter(fn (PayTry $try) => in_array($try->state, ['paying', 'unsure', 'paid'], true) || ($try === $last && $try->state === 'failed'));
        $owner = $member->may(Permission::Billing);
        $away = $owner && $shown->contains(fn (PayTry $try) => $try->state === 'paid') && GiveBack::withRider($order);

        return array_values($shown->map(fn (PayTry $try) => [
            'id' => $try->id, 'amount' => $try->amount, 'state' => match (true) {
                $try->settled_at !== null => 'settled',
                $try->state === 'paid' && $try->placed_at === null => 'no_place',
                default => $try->state,
            },
            'why' => $try->reason, 'trx' => $try->trx_id, 'at' => ($try->paid_at ?? $try->created_at)->toIso8601String(), 'asks' => $try->next_ask_at !== null,
            'may_back' => $owner && ! ($away && $try->placed_at !== null) ? self::most($try, $order) : 0,
            'backs' => array_values($try->backs->map(fn (PayBack $back) => [
                'id' => $back->id, 'amount' => $back->amount, 'state' => $back->state, 'trx' => $back->trx_id, 'by' => $back->by_name, 'asks' => $back->next_ask_at !== null, 'at' => $back->created_at->toIso8601String(),
            ])->all()),
        ])->all());
    }

    /** The most that can go back now. The same rules decide again when somebody presses. */
    private static function most(PayTry $try, Order $order): int
    {
        $backs = $try->backs->where('state', '<>', 'failed');
        if ($try->state !== 'paid' || $try->settled_at !== null || $try->account?->keys === null || $try->paid_at?->lt(now()->subDays(GiveBack::DAYS)) === true || $backs->contains(fn (PayBack $back) => $back->state !== 'done')) {
            return 0;
        }
        $left = ($try->may_go_back ?? $try->amount) - (int) $backs->sum('amount');

        return max(0, $try->placed_at === null ? $left : min($left, $order->paid));
    }
}
