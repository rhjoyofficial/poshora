<?php

namespace App\Modules\Buying;

use App\Modules\Buying\Models\Purchase;
use App\Modules\Buying\Models\PurchaseLine;
use App\Modules\Stock\Enums\Kind;
use App\Modules\Stock\Models\Move;

/** What of a purchase has gone back to the supplier already. */
final class SentBack
{
    /** @return array<int, array{pieces: int, amount: int}> variant id => what went back, and what the supplier owes for it */
    public static function of(Purchase $purchase): array
    {
        return self::all([$purchase])[$purchase->id];
    }

    /**
     * @param  iterable<Purchase>  $purchases
     * @return array<int, array<int, array{pieces: int, amount: int}>> purchase id => variant id => what went back
     */
    public static function all(iterable $purchases): array
    {
        $lines = $gone = [];
        foreach ($purchases as $purchase) {
            $gone[$purchase->id] = [];
            foreach ($purchase->lines as $line) {
                $lines[$purchase->id][$line->variant_id] = $line;
            }
        }
        $rows = Move::query()->where(['ref_type' => 'purchase', 'kind' => Kind::SentBack->value])->whereIn('ref_id', array_keys($gone))
            ->groupBy('ref_id', 'variant_id')->selectRaw('ref_id, variant_id, -sum(change) as pieces, sum(total_cost) as cost')->toBase()->get();
        foreach ($rows as $row) {
            $pieces = (int) $row->pieces;
            // The stock let go of them with their transport. The supplier gives back only the price.
            $gone[(int) $row->ref_id][(int) $row->variant_id] = ['pieces' => $pieces, 'amount' => (int) $row->cost - self::transport($lines[(int) $row->ref_id][(int) $row->variant_id], $pieces)];
        }

        return $gone;
    }

    /** The transport of the first so many pieces of a line. */
    public static function transport(PurchaseLine $line, int $pieces): int
    {
        return intdiv($line->share * $pieces, $line->quantity);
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
