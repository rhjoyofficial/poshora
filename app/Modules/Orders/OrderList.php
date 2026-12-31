<?php

namespace App\Modules\Orders;

use App\Modules\Couriers\Models\Parcel;
use App\Modules\Help\LookIn;
use App\Modules\Orders\Enums\Mark;
use App\Modules\Orders\Enums\OrderState;
use App\Modules\Orders\Models\Order;
use App\Support\Phone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;

/** The orders a person may see, a page at a time. */
final class OrderList
{
    public const PER_PAGE = 30;

    /** More than this is a list of its own. */
    public const AROUND = 20;

    /** What somebody sees who only packs. */
    public const TO_PACK = [OrderState::Confirmed, OrderState::Packed];

    /**
     * @param  list<OrderState>  $states
     * @return Paginator<int, Order>
     */
    public function page(array $states, string $search, ?Mark $mark = null, ?int $tag = null): Paginator
    {
        return Order::query()->whereIn('state', $states)
            ->when($mark !== null, fn (Builder $query) => $mark === Mark::Part ? $query->whereNotNull('came_back') : $query->where('mark', $mark))
            ->when($tag !== null, fn (Builder $query) => $query->whereIn('id', DB::table('order_tags')->where('tag_id', $tag)->select('order_id')))
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $either) => self::search($either, $search)
                // The code on a parcel in the hand finds its order too.
                ->when(preg_match('/^[A-Za-z0-9_.:\/-]{5,60}$/D', $search) === 1, fn (Builder $code) => $code->orWhereIn('id', Parcel::query()->whereIn('code', [$search, strtoupper($search)])->select('order_id')))))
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
     * Other orders that belong together with this one: the same number in either place, or the same address.
     *
     * @return list<array{order: Order, why: 'phone'|'address'}> the newest first, one more than AROUND when there are more
     */
    public static function around(Order $order): array
    {
        $phones = array_filter([$order->phone, $order->phone2]);
        $others = fn (): Builder => Order::query()->whereKeyNot($order->id)->orderByDesc('id')->limit(self::AROUND + 1);
        $found = $others()->where(fn (Builder $either) => $either->whereIn('phone', $phones)->orWhereIn('phone2', $phones))->get();
        $near = $order->address_key === null ? $found->take(0) : $others()->where('address_key', $order->address_key)->get();
        // An address with so many orders is a market or an office, and says nothing about one buyer.
        $near = $near->count() > self::AROUND ? $near->take(0) : $near->whereNotIn('id', $found->modelKeys());

        $all = [];
        foreach ($found as $one) {
            $all[] = ['order' => $one, 'why' => 'phone'];
        }
        foreach ($near as $one) {
            $all[] = ['order' => $one, 'why' => 'address'];
        }

        return $all;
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
        $digits = preg_replace('/[\s-]/', '', Phone::latinDigits($search)) ?? '';
        if (LookIn::runs()) {
            return $numbers && preg_match('/^\d{1,9}$/D', $digits) === 1 ? $query->where('number', (int) $digits) : self::named($query, $search);
        }
        if ($phone !== null) {
            return $query->where(fn (Builder $either) => $either->where('phone', $phone)->when($numbers, fn (Builder $or) => $or->orWhere('phone2', $phone)));
        }

        if (preg_match('/^\d{1,11}$/D', $digits) === 1) {
            return $query->where(fn (Builder $either) => $either->where('phone', 'like', "%$digits%")
                ->when($numbers, fn (Builder $or) => $or->orWhere('phone2', 'like', "%$digits%"))
                ->when($numbers && strlen($digits) <= 9, fn (Builder $or) => $or->orWhere('number', (int) $digits)));
        }

        return self::named($query, $search);
    }

    /**
     * @template T of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<T>  $query
     * @return Builder<T>
     */
    private static function named(Builder $query, string $search): Builder
    {
        return $query->where('name', 'ilike', '%'.addcslashes($search, '%_\\').'%');
    }
}
