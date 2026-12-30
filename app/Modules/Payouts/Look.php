<?php

namespace App\Modules\Payouts;

use App\Modules\Payouts\Models\Payout;
use App\Modules\Payouts\Models\PayoutColumns;

/** Reads an open payment again and again, always from its own file. */
final class Look
{
    public function __construct(private readonly Matching $matching) {}

    public function at(Payout $payout): Looked
    {
        $said = PayoutColumns::query()->where('courier', mb_strtolower($payout->courier))->value('columns') ?? [];
        $reading = Reading::of($payout->sheet ?? [], $said);
        if (! $reading->isEnough()) {
            return new Looked($reading, false, [], [], null);
        }
        ['rows' => $rows, 'total' => $total] = $reading->rows();
        ['pairs' => $pairs, 'missing' => $missing] = $this->matching->of($payout->courier, $rows, $payout->day);

        return new Looked($reading, true, $pairs, $missing, $total);
    }
}
