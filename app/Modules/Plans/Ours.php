<?php

namespace App\Modules\Plans;

use App\Modules\Payments\PayKeys;

/** Our own account at the payment company, where shops pay their bills. */
final class Ours
{
    /** Null when bills cannot be paid. Then every shop has all it needs for nothing. */
    public static function keys(): ?PayKeys
    {
        $keys = array_map(fn (mixed $word): string => is_string($word) ? $word : '', (array) config('poshora.bills.keys'));

        return match (config('poshora.pay.driver')) {
            'practice' => app()->isProduction() ? null : PayKeys::from(array_fill_keys(PayKeys::NAMES, 'ours')),
            'real' => blank(config('poshora.pay.bkash')) || in_array('', array_map(fn (string $name): string => $keys[$name] ?? '', PayKeys::NAMES), true) ? null : PayKeys::from($keys),
            default => null,
        };
    }

    /** Nobody is stopped as long as there is no way to pay. */
    public static function ready(): bool
    {
        return self::keys() !== null;
    }
}
