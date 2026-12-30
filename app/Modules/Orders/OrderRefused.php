<?php

namespace App\Modules\Orders;

use Closure;
use Illuminate\Database\QueryException;
use RuntimeException;

final class OrderRefused extends RuntimeException
{
    /**
     * @param  'closed'|'basket'|'changed'|'coupon'|'busy'|'old_page'|'step'|'short'|'advance'|'lowered'|'delivery'|'paid'|'payment'|'parcel'  $reason
     * @param  int|null  $variantId  the size that stands in the way
     */
    public function __construct(public readonly string $reason, public readonly ?int $variantId = null)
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
            throw $e->getCode() === 'PS008' ? new self('parcel') : $e;
        }
    }
}
