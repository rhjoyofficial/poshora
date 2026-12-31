<?php

namespace App\Modules\Couriers;

use App\Modules\Catalogue\Models\Variant;
use App\Modules\Orders\Models\OrderLine;

/** What the goods of an order weigh, added up from what the seller saved for each size. */
final class Weight
{
    /** What is filled in when nobody has saved a weight. */
    public const USUAL = 500;

    public const MOST = 30_000;

    /**
     * @param  list<int>  $orders
     * @return array<int, array{grams: int, missing: list<string>, over: int|null}> by order. Missing only when some sizes have a weight and others not;
     *                                                                              over: what it really weighs, when that is more than one parcel takes
     */
    public static function of(array $orders): array
    {
        $lines = OrderLine::query()->whereIn('order_id', $orders)->orderBy('id')->get()->groupBy('order_id');
        $grams = Variant::query()->whereKey($lines->flatten()->pluck('variant_id')->unique()->all())->pluck('grams', 'id');

        $all = [];
        foreach ($orders as $order) {
            $mine = $lines->get($order, collect());
            $missing = $mine->filter(fn (OrderLine $line) => ($grams[$line->variant_id] ?? null) === null);
            $sum = (int) $mine->sum(fn (OrderLine $line) => $line->quantity * (int) ($grams[$line->variant_id] ?? 0));
            $all[$order] = [
                'grams' => $missing->isEmpty() && $sum > 0 ? min($sum, self::MOST) : self::USUAL,
                'over' => $missing->isEmpty() && $sum > self::MOST ? $sum : null,
                'missing' => $missing->count() === $mine->count() ? [] : array_values(array_unique($missing->map(fn (OrderLine $line) => trim("$line->name $line->label"))->all())),
            ];
        }

        return $all;
    }
}
