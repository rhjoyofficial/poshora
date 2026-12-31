<?php

namespace App\Modules\Payments\Contracts;

use App\Modules\Payments\Models\PayAccount;
use App\Modules\Payments\Models\PayTry;
use App\Modules\Payments\PayKeys;
use Illuminate\Database\Eloquent\Builder;

/** What a payment is for: an order of a buyer, or a bill of ours. */
interface PaidFor
{
    /** @return array<string, int> the column of a try that names it */
    public function ids(): array;

    /**
     * Holds it until the transaction ends and says why it takes no money.
     *
     * @return 'closed'|'amount'|'parcel'|'open'|null
     */
    public function not(int $amount): ?string;

    /** The shop's account that the money goes to. Null when it goes to ours. */
    public function account(): ?PayAccount;

    /** Null when nobody can pay now. */
    public function keys(): ?PayKeys;

    /** @return Builder<PayTry> the tries that count when somebody presses too often */
    public function tries(): Builder;
}
