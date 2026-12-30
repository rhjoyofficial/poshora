<?php

namespace App\Modules\Buying;

use App\Modules\Buying\Models\Purchase;
use App\Modules\Stock\Enums\Kind;
use App\Modules\Stock\Models\Move;

/** What of a purchase has gone back to the supplier already. */
final class SentBack
{
    /** @return array<int, array{pieces: int, amount: int}> variant id => what went back */
    public static function of(Purchase $purchase): array
    {
        return Move::query()->where(['ref_type' => 'purchase', 'ref_id' => $purchase->id, 'kind' => Kind::SentBack->value])
            ->groupBy('variant_id')->selectRaw('variant_id, -sum(change) as pieces, sum(total_cost) as amount')->toBase()->get()
            ->mapWithKeys(fn (object $row) => [(int) $row->variant_id => ['pieces' => (int) $row->pieces, 'amount' => (int) $row->amount]])->all();
    }

    /**
     * The money for some pieces of a line. The last ones take what is left, so that all
     * of them together are exactly the line.
     */
    public static function worth(int $amount, int $quantity, int $goneAmount, int $gonePieces, int $pieces): int
    {
        return $gonePieces + $pieces === $quantity
            ? $amount - $goneAmount
            : (int) bcdiv(bcmul((string) $amount, (string) $pieces), (string) $quantity, 0);
    }
}
