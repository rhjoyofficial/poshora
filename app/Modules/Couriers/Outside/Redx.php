<?php

namespace App\Modules\Couriers\Outside;

use App\Modules\Couriers\Booking;
use App\Modules\Couriers\Contracts\Courier;
use App\Modules\Couriers\CourierFailed;
use App\Modules\Couriers\Enums\Phase;
use App\Modules\Couriers\Models\CourierAccount;
use App\Modules\Couriers\Models\Parcel;
use App\Modules\Couriers\Said;
use Illuminate\Http\Client\PendingRequest;

final class Redx implements Courier
{
    private const FIELDS = [
        'customer_name' => 'name', 'customer_phone' => 'phone', 'customer_address' => 'address', 'delivery_area' => 'area', 'delivery_area_id' => 'area',
        'cash_collection_amount' => 'collect', 'parcel_weight' => 'weight', 'instruction' => 'note', 'pickup_store_id' => 'place',
    ];

    public function check(CourierAccount $account): array
    {
        $body = Line::answer(fn () => $this->line($account)->get('pickup/stores'), aboutKeys: true);

        return Places::read($body['pickup_stores'] ?? $body['data'] ?? [], 'id', ['name']);
    }

    public function book(CourierAccount $account, Booking $booking): Said
    {
        if ($booking->areaId === null) {
            throw new CourierFailed('refused', ['area']);
        }

        $body = Line::answer(fn () => $this->line($account)->post('parcel', array_filter([
            'customer_name' => $booking->name, 'customer_phone' => $booking->phone, 'customer_address' => $booking->address,
            'delivery_area' => $booking->areaName, 'delivery_area_id' => (int) $booking->areaId, 'merchant_invoice_id' => $booking->ref,
            'cash_collection_amount' => (string) $booking->taka(), 'parcel_weight' => $booking->weight, 'value' => intdiv($booking->worth, 100),
            // They have no place for a second number.
            'instruction' => trim(($booking->phone2 === null ? '' : "Phone 2: $booking->phone2. ").$booking->note) ?: null, 'pickup_store_id' => $account->place === null ? null : (int) $account->place,
        ], fn ($value) => $value !== null)), takes: true, names: ($booking->phone2 === null ? [] : ['instruction' => 'note_phone2']) + self::FIELDS);

        $data = is_array($body['data'] ?? null) ? $body['data'] : [];
        $id = Line::sign($body['tracking_id'] ?? $body['tracking_number'] ?? $data['tracking_id'] ?? null) ?? throw new CourierFailed('unsure');

        return new Said('pickup-pending', Phase::Waiting, $id, $id);
    }

    public function ask(CourierAccount $account, Parcel $parcel): ?Said
    {
        if ($parcel->outside_id === null) {
            return null;
        }
        $body = Line::answer(fn () => $this->line($account)->get('parcel/info/'.rawurlencode((string) $parcel->outside_id)));
        if ($body === null) {
            return null;
        }
        $data = is_array($body['parcel'] ?? null) ? $body['parcel'] : $body;
        $word = Line::sign($data['status'] ?? null) ?? throw new CourierFailed('away');

        return new Said($word, match (Line::word($word)) {
            'pickup pending', 'pickup requested', 'pending', 'created' => Phase::Waiting,
            'picked up', 'in transit', 'ready for delivery', 'delivery in progress', 'agent area change', 'agent returning' => Phase::Moving,
            'delivered' => Phase::Delivered,
            'partially delivered', 'partial delivered' => Phase::Part,
            'returned', 'cancelled' => Phase::Back,
            'agent hold', 'hold' => Phase::Held,
            'lost', 'damaged' => Phase::Lost,
            default => Phase::Unknown,
        }, null, null, Line::poisha($data['charge'] ?? null));
    }

    public function cancel(CourierAccount $account, Parcel $parcel): void
    {
        Line::answer(fn () => $this->line($account)->patch('parcels', [
            'entity_type' => 'parcel-tracking-id', 'entity_id' => $parcel->outside_id,
            'update_details' => ['property_name' => 'status', 'new_value' => 'cancelled', 'reason' => 'Cancelled by the seller'],
        ]), takes: true);
    }

    public function areas(CourierAccount $account, string $search): array
    {
        $query = preg_match('/^\d{4}$/D', $search) === 1 ? ['post_code' => $search] : ['district_name' => $search];
        $body = Line::answer(fn () => $this->line($account)->get('areas', $query));

        return Places::read($body['areas'] ?? $body['data'] ?? [], 'id', ['name']);
    }

    private function line(CourierAccount $account): PendingRequest
    {
        $token = preg_replace('/^Bearer\s+/i', '', $account->keys['token']);

        return Line::to((string) config('poshora.couriers.redx'), ['API-ACCESS-TOKEN' => "Bearer $token"]);
    }
}
