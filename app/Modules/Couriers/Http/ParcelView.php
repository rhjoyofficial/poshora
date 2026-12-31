<?php

namespace App\Modules\Couriers\Http;

use App\Modules\Couriers\CourierDesk;
use App\Modules\Couriers\Enums\CourierName;
use App\Modules\Couriers\Enums\Phase;
use App\Modules\Couriers\Models\CourierAccount;
use App\Modules\Couriers\Models\Parcel;
use App\Modules\Couriers\ParcelRefused;
use App\Modules\Couriers\Weight;
use App\Modules\Orders\Enums\OrderState;
use App\Modules\Orders\Http\OrderView;
use App\Modules\Orders\Models\Order;

/** A parcel in words for the people of the shop. */
final class ParcelView
{
    /**
     * What stands beside an order: its parcel, and the accounts it could go to.
     *
     * @return array<string, mixed>|null
     */
    public static function box(Order $order, OrderView $view): ?array
    {
        $parcel = Parcel::query()->with('account')->where('order_id', $order->id)->where('state', '<>', 'cancelled')->orderByDesc('id')->first();
        $waits = in_array($order->state, [OrderState::Confirmed, OrderState::Packed], true);
        // A try that failed long ago says nothing about an order that is already on its way.
        $parcel = $parcel?->state === 'refused' && ! $waits ? null : $parcel;
        if (! $view->books()) {
            return $parcel === null || $parcel->state === 'refused' ? null : ['parcel' => self::short($parcel), 'accounts' => []];
        }
        $free = $parcel === null || $parcel->state === 'refused';
        if ($free && ! $waits && $order->state !== OrderState::Sent) {
            return null;
        }

        $weight = $free && $waits ? Weight::of([$order->id])[$order->id] : null;

        return [
            'weight' => $weight['grams'] ?? null, // What a person wrote for an earlier try stands in the field, so then there is nothing to say about it.
            'no_weight' => $parcel === null ? $weight['missing'] ?? [] : [], 'heavy' => $parcel === null ? $weight['over'] ?? null : null,
            'parcel' => $parcel === null ? null : self::one($parcel), 'accounts' => $free && $waits ? self::choices(app(CourierDesk::class)) : [],
            // One that was ended by hand can still be with the courier.
            'before' => $free && $waits && ($ended = Parcel::query()->ended()->where('order_id', $order->id)->latest('id')->first()) !== null ? self::why($ended) : null,
            'may_book' => $free && $waits, 'may_type' => $free, 'over' => ! $waits && $order->state !== OrderState::Sent,
        ];
    }

    /** @return array<string, mixed> */
    public static function one(Parcel $parcel): array
    {
        $courier = $parcel->account_id === null ? null : CourierName::tryFrom($parcel->courier);
        $waits = $parcel->state === 'booked' && ($parcel->account_id === null || $parcel->phase === Phase::Waiting);

        return [
            'id' => $parcel->id, 'ref' => $parcel->ref, 'courier' => $parcel->courierLabel(), 'code' => $parcel->code, 'state' => $parcel->state, 'phase' => $parcel->phase->value,
            'follow' => $parcel->follow(),
            'collect' => $parcel->collect, 'charge' => $parcel->charge, 'weight' => $parcel->weight, 'by_hand' => $parcel->account_id === null,
            'said_at' => $parcel->said_at?->toIso8601String(), 'why' => self::why($parcel),
            // What can be done with it now.
            'cancel' => ! $waits ? null : ($courier === null || $courier->cancels() ? 'here' : 'phone'),
            'settle' => $parcel->state === 'unsure', 'end' => $parcel->mayEnd(), 'recode' => $courier !== null && $parcel->state === 'booked' && $parcel->phase === Phase::Unknown,
            'look' => $parcel->looked_at === null && $parcel->state === 'booked' && ($parcel->phase->needsPerson() || $parcel->reason !== null),
        ];
    }

    /**
     * Only what a packer needs to stick on the parcel.
     *
     * @return array<string, mixed>
     */
    public static function short(Parcel $parcel): array
    {
        return array_intersect_key(self::one($parcel), array_flip(['id', 'courier', 'code', 'state', 'phase']));
    }

    /** Why it stopped or needs a person. */
    public static function why(Parcel $parcel): ?string
    {
        if ($parcel->reason === null) {
            return $parcel->state === 'booked' && $parcel->phase->needsPerson() ? (string) __("couriers.look.{$parcel->phase->value}") : null;
        }
        [$why, $fields] = [strtok($parcel->reason, ','), array_slice(explode(',', $parcel->reason), 1)];
        $names = implode(', ', array_map(fn (string $field) => (string) __("couriers.fields.$field"), $fields));

        return (string) __($names === '' ? "couriers.why.$why" : 'couriers.why.fields', ['courier' => $parcel->courierLabel(), 'fields' => $names, 'code' => $parcel->code ?? $parcel->ref]);
    }

    public static function refusal(ParcelRefused $e): string
    {
        return (string) __("couriers.refused.$e->reason");
    }

    /**
     * The accounts a parcel can go to now, the usual one first.
     *
     * @return list<array<string, mixed>>
     */
    public static function choices(CourierDesk $desk): array
    {
        $accounts = CourierAccount::query()->where('state', 'ready')->whereIn('courier', $desk->offered())->orderByDesc('usual')->orderBy('id')->get()->all();

        return array_map(fn (CourierAccount $account) => [
            'id' => $account->id, 'name' => $account->courier->label(), 'place' => $account->place_name,
            'ready' => ! $account->courier->needsPlace() || $account->place !== null, 'area' => $account->courier->needsArea(),
        ], array_values($accounts));
    }
}
