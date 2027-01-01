<?php

namespace App\Modules\Orders;

use Closure;
use Illuminate\Database\QueryException;
use RuntimeException;

final class OrderRefused extends RuntimeException
{
    /**
     * @param  'closed'|'basket'|'changed'|'coupon'|'busy'|'old_page'|'step'|'short'|'advance'|'lowered'|'delivery'|'paid'|'payment'|'parcel'|'twice'|'checked'|'part'|'part_pieces'|'part_money'|'plan'|'used'|'written'|'claim'  $reason
     * @param  int|null  $variantId  the size that stands in the way
     * @param  int|null  $number  the order that was already made from this page
     */
    public function __construct(public readonly string $reason, public readonly ?int $variantId = null, public readonly ?int $number = null)
    {
        parent::__construct($reason);
    }

    /**
     * What a courier was told cannot change any more. The database keeps that rule,
     * and here its no becomes ours.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     *
     * @throws self
     */
    public static function whenWithCourier(Closure $work): mixed
    {
        try {
            return $work();
        } catch (QueryException $e) {
            throw match ($e->getCode()) {
                'PS008' => new self('parcel'),
                // The goods are on the shelf again.
                'PS010' => new self('checked'),
                'PS014' => new self('used'),
                'PS015' => new self('written'),
                default => $e,
            };
        }
    }
}
