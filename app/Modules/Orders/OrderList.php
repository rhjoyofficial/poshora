<?php

namespace App\Modules\Orders;

use App\Modules\Orders\Enums\OrderState;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\UnfinishedOrder;
use App\Support\Phone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;

/** The orders a person may see, a page at a time. */
final class OrderList
{
    public const PER_PAGE = 30;

    /** What somebody sees who only packs. */
    public const TO_PACK = [OrderState::Confirmed, OrderState::Packed];

    /**
     * @param  list<OrderState>  $states
     * @return Paginator<int, Order>
     */
    public function page(array $states, string $search): Paginator
    {
        return Order::query()->whereIn('state', $states)
            ->when($search !== '', fn (Builder $query) => self::search($query, $search))
            ->orderByDesc('id')->simplePaginate(self::PER_PAGE);
    }

    /** @return array<string, int> every state, also the empty ones */
    public function counts(): array
    {
        $found = Order::query()->toBase()->groupBy('state')->selectRaw('state, count(*) as orders')->pluck('orders', 'state');

        $counts = [];
        foreach (OrderState::cases() as $state) {
            $counts[$state->value] = (int) ($found[$state->value] ?? 0);
        }

        return $counts;
    }

    /**
     * Left checkouts, without those where the same phone ordered afterwards.
     *
     * @return Builder<UnfinishedOrder>
     */
    public static function unfinished(): Builder
    {
        return UnfinishedOrder::query()->whereNotExists(fn ($query) => $query->select(DB::raw(1))->from('orders')
            ->whereColumn('orders.phone', 'unfinished_orders.phone')->whereColumn('orders.shop_id', 'unfinished_orders.shop_id')
            ->whereColumn('orders.created_at', '>=', 'unfinished_orders.created_at'));
    }

    /**
     * A number can be an order number or a part of a phone number.
     *
     * @template T of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<T>  $query
     * @return Builder<T>
     */
    public static function search(Builder $query, string $search, bool $numbers = true): Builder
    {
        $phone = Phone::normalise($search);
        if ($phone !== null) {
            return $query->where('phone', $phone);
        }

        $digits = preg_replace('/[\s-]/', '', Phone::latinDigits($search)) ?? '';
        if (preg_match('/^\d{1,11}$/D', $digits) === 1) {
            return $query->where(fn (Builder $either) => $either->where('phone', 'like', "%$digits%")
                ->when($numbers && strlen($digits) <= 9, fn (Builder $or) => $or->orWhere('number', (int) $digits)));
        }

        return $query->where('name', 'ilike', '%'.addcslashes($search, '%_\\').'%');
    }
}
