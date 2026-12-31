<?php

namespace App\Modules\Payments\Outside;

use App\Modules\Payments\Contracts\PayDoor;
use App\Modules\Payments\PayFailed;
use App\Modules\Payments\PayKeys;
use App\Modules\Payments\Told;

/** No payment company is set up. Whoever asks is told that nobody answers, and no money is said to have moved. */
final class NoPay implements PayDoor
{
    public function check(PayKeys $keys): void
    {
        throw new PayFailed('away');
    }

    public function begin(PayKeys $keys, string $invoice, int $amount, string $back): array
    {
        throw new PayFailed('away');
    }

    public function finish(PayKeys $keys, string $paymentId): Told
    {
        throw new PayFailed('away');
    }

    public function ask(PayKeys $keys, string $paymentId): ?Told
    {
        throw new PayFailed('away');
    }

    public function giveBack(PayKeys $keys, string $paymentId, string $trx, int $amount, string $about): string
    {
        throw new PayFailed('away');
    }

    public function gaveBack(PayKeys $keys, string $paymentId, string $trx): array
    {
        throw new PayFailed('away');
    }
}
