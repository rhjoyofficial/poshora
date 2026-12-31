<?php

namespace App\Modules\Payments;

use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Contracts\PaidFor;
use App\Modules\Payments\Models\PayAccount;
use App\Modules\Payments\Models\PayTry;
use Illuminate\Database\Eloquent\Builder;

final class ForOrder implements PaidFor
{
    private readonly ?PayAccount $account;

    public function __construct(private readonly int $id)
    {
        $this->account = PayAccount::current()->where('state', 'ready')->first();
    }

    public function ids(): array
    {
        return ['order_id' => $this->id];
    }

    public function not(int $amount): ?string
    {
        return Taking::not(Order::query()->lockForUpdate()->find($this->id), $amount);
    }

    public function account(): ?PayAccount
    {
        return $this->account;
    }

    public function keys(): ?PayKeys
    {
        return $this->account?->words();
    }

    public function tries(): Builder
    {
        return PayTry::query()->where('order_id', $this->id);
    }
}
