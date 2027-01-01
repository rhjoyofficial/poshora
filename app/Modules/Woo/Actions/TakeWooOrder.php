<?php

namespace App\Modules\Woo\Actions;

use App\Modules\Orders\Actions\BringOrder;
use App\Modules\Orders\OrderRefused;
use App\Modules\Woo\FindGoods;
use App\Modules\Woo\Models\WooOrder;
use App\Modules\Woo\Models\WooShop;
use App\Modules\Woo\TheirOrder;
use App\Modules\Woo\WooFailed;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Makes an order of ours from one of theirs, once. What is not clear waits for a person, with the reason.
 * An order that is here already is never changed from over there: only what they say about it is noted.
 */
final class TakeWooOrder
{
    public function __construct(private readonly FindGoods $find, private readonly BringOrder $bring) {}

    public function __invoke(WooShop $shop, TheirOrder $their): void
    {
        $at = ['address' => $shop->address, 'number' => $their->number];
        $said = ['there' => $their->there, 'paid' => $their->isPaid()];
        $row = WooOrder::query()->where($at)->first();
        if ($row === null && $their->isNothing()) {
            return;
        }
        if ($row !== null && ($row->state !== 'waits' || $their->isNothing())) {
            $row->update([...$said, 'tried_at' => now()]);

            return;
        }

        // Their site is asked before anything is locked.
        $goods = $missing = [];
        $isSilent = false;
        $lines = $their->lines();
        foreach ($lines ?? [] as $line) {
            try {
                $good = ($this->find)($shop, $line);
            } catch (WooFailed) {
                // Their site says nothing about this one product. The order waits and is tried again, and the ones behind it come.
                $isSilent = true;

                continue;
            }
            if ($good?->variant_id === null) {
                $missing[] = $good->id ?? 0;
            } else {
                $one = $goods[$good->variant_id] ?? ['pieces' => 0, 'sum' => 0];
                $goods[$good->variant_id] = ['pieces' => $one['pieces'] + $line['pieces'], 'sum' => $one['sum'] + $line['sum']];
            }
        }

        $pieces = array_map(fn (array $one) => $one['pieces'], $goods);
        $now = [...$said, 'total' => $their->total(), 'tried_at' => now()];
        WooOrder::query()->insertOrIgnore([...$at, ...$now, 'shop_id' => $shop->shop_id, 'shown' => $their->shown(), 'state' => 'waits', 'why' => 'fault', 'created_at' => DB::raw('now()'), 'updated_at' => DB::raw('now()')]);
        try {
            DB::transaction(function () use ($at, $now, $their, $lines, $goods, $pieces, $missing, $isSilent): void {
                $row = WooOrder::query()->where($at)->lockForUpdate()->firstOrFail();
                // Somebody was quicker.
                if ($row->state !== 'waits') {
                    return;
                }
                [$why, $order] = $this->make($row, $their, $lines, $goods, $missing, $isSilent);
                $row->update([...$now, 'state' => $order === null ? 'waits' : 'made', 'why' => $why, 'missing' => $missing, 'goods' => (object) ($order === null ? $pieces : []), 'order_id' => $order]);
            }, 3);
        } catch (Throwable $e) {
            // One bad order does not hold up the ones behind it. When it is the database itself, this line fails too.
            report($e);
            WooOrder::query()->where($at)->where('state', 'waits')->update([...$now, 'why' => 'fault', 'goods' => json_encode((object) $pieces)]);
        }
    }

    /**
     * @param  list<array<string, int|string>>|null  $lines
     * @param  array<int, array{pieces: int, sum: int}>  $goods
     * @param  list<int>  $missing
     * @return array{string|null, int|null} what stands in the way, or the order
     */
    private function make(WooOrder $row, TheirOrder $their, ?array $lines, array $goods, array $missing, bool $isSilent): array
    {
        $buyer = $their->buyer();
        $total = $their->total();
        $delivery = $their->delivery();
        $why = match (true) {
            ! $their->isToSend() => 'state',
            $total === null || $delivery === null => 'money',
            $lines === null || max([0, ...array_column($goods, 'pieces')]) > 1000 => 'big',
            $missing !== [] => 'goods',
            $isSilent => 'silent',
            $goods === [] => 'goods',
            $buyer === null => 'buyer',
            default => null,
        };
        if ($why !== null) {
            return [$why, null];
        }
        try {
            return [null, ($this->bring)($buyer, $goods, $delivery, $total, $row->once_key)->id];
        } catch (OrderRefused $e) {
            return [match ($e->reason) {
                'plan' => 'plan', 'basket' => 'goods', default => 'money'
            }, null];
        }
    }
}
