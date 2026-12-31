<?php

namespace App\Modules\Payments\Contracts;

use App\Modules\Payments\PayFailed;
use App\Modules\Payments\PayKeys;
use App\Modules\Payments\Told;

/** One payment company. Every call may throw PayFailed. */
interface PayDoor
{
    /**
     * Are these keys good?
     *
     * @throws PayFailed
     */
    public function check(PayKeys $keys): void;

    /**
     * Opens a page where the buyer pays. No money moves yet.
     *
     * @param  string  $back  where the buyer comes back to
     * @return array{id: string, link: string}
     *
     * @throws PayFailed
     */
    public function begin(PayKeys $keys, string $invoice, int $amount, string $back): array;

    /**
     * Takes the money. Works once for each payment, whatever comes of it.
     *
     * @throws PayFailed
     */
    public function finish(PayKeys $keys, string $paymentId): Told;

    /**
     * Only asks. Null when they do not know the payment.
     *
     * @throws PayFailed
     */
    public function ask(PayKeys $keys, string $paymentId): ?Told;

    /**
     * Sends money back and gives their number for it.
     *
     * @throws PayFailed
     */
    public function giveBack(PayKeys $keys, string $paymentId, string $trx, int $amount, string $about): string;

    /**
     * Everything that went back so far, and what is still on its way. What they refused is not in it.
     *
     * @return array<string, array{int, bool}> their number => poisha, and whether it has arrived
     *
     * @throws PayFailed
     */
    public function gaveBack(PayKeys $keys, string $paymentId, string $trx): array;
}
