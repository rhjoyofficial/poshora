<?php

namespace App\Modules\Payments;

/** What the payment company says about one payment. Amounts in poisha. */
final class Told
{
    public function __construct(
        public readonly bool $paid,
        public readonly ?string $trx = null,
        public readonly ?int $amount = null,
        public readonly ?string $currency = null,
        public readonly ?string $invoice = null,
        public readonly ?int $credited = null,
        public readonly ?int $fee = null,
        public readonly ?int $mayGoBack = null,
    ) {}
}
