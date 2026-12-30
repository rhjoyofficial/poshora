<?php

namespace App\Modules\Orders;

use App\Modules\Orders\Models\Order;
use Illuminate\Support\Carbon;

/**
 * How earlier parcels to one phone ended, counted from this shop's own orders.
 * It is advice for a person. Nothing is refused because of it.
 */
final class BuyerHistory
{
    private function __construct(public readonly int $took, public readonly int $returned, public readonly ?Carbon $lastReturn) {}

    /**
     * @param  list<string>  $phones
     * @return array<string, self>
     */
    public static function of(array $phones): array
    {
        $found = $phones === [] ? collect() : Order::query()->toBase()
            ->whereIn('phone', $phones)->whereIn('state', ['delivered', 'returned'])
            ->groupBy('phone')
            ->selectRaw("phone, count(*) filter (where state = 'delivered') as took, count(*) filter (where state = 'returned') as returned,
                max(ended_at) filter (where state = 'returned') as last_return")
            ->get()->keyBy('phone');

        $all = [];
        foreach ($phones as $phone) {
            $row = $found->get($phone);
            $all[$phone] = new self((int) ($row->took ?? 0), (int) ($row->returned ?? 0), isset($row->last_return) ? Carbon::parse($row->last_return) : null);
        }

        return $all;
    }

    public function parcels(): int
    {
        return $this->took + $this->returned;
    }

    public function isUnder(int $percent, int $atLeast): bool
    {
        return $this->parcels() >= $atLeast && $this->took * 100 < $percent * $this->parcels();
    }
}
