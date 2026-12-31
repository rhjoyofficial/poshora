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

final class Steadfast implements Courier
{
    private const FIELDS = [
        'recipient_name' => 'name', 'recipient_phone' => 'phone', 'recipient_address' => 'address', 'cod_amount' => 'collect', 'note' => 'note', 'alternative_phone' => 'phone2',
    ];

    public function check(CourierAccount $account): array
    {
        Line::answer(fn () => $this->line($account)->get('get_balance'), aboutKeys: true);

        return [];
    }

    public function book(CourierAccount $account, Booking $booking): Said
    {
        $body = Line::answer(fn () => $this->line($account)->post('create_order', array_filter([
            'invoice' => $booking->ref, 'recipient_name' => $booking->name, 'recipient_phone' => $booking->phone, 'alternative_phone' => $booking->phone2,
            'recipient_address' => $booking->address, 'cod_amount' => $booking->taka(), 'note' => $booking->note,
            'item_description' => $booking->goods, 'total_lot' => $booking->pieces, 'delivery_type' => 0,
        ], fn ($value) => $value !== null)), takes: true, names: self::FIELDS);

        $parcel = is_array($body['consignment'] ?? null) ? $body['consignment'] : [];
        // Without a number we cannot say it was taken. It is looked up by our own name for it.
        $id = Line::sign($parcel['consignment_id'] ?? null) ?? throw new CourierFailed('unsure');

        return $this->said($parcel['status'] ?? null, $id, Line::sign($parcel['tracking_code'] ?? null));
    }

    public function ask(CourierAccount $account, Parcel $parcel): ?Said
    {
        $path = $parcel->outside_id === null ? 'status_by_invoice/'.rawurlencode($parcel->ref) : 'status_by_cid/'.rawurlencode($parcel->outside_id);
        $body = Line::answer(fn () => $this->line($account)->get($path));

        return $body === null ? null : $this->said($body['delivery_status'] ?? null);
    }

    public function cancel(CourierAccount $account, Parcel $parcel): void
    {
        // They have no such call. The page tells the seller to phone them.
        throw new CourierFailed('refused');
    }

    public function areas(CourierAccount $account, string $search): array
    {
        return [];
    }

    private function said(mixed $status, ?string $id = null, ?string $code = null): Said
    {
        $word = Line::sign($status) ?? throw new CourierFailed($id === null ? 'away' : 'unsure');

        return new Said($word, match (Line::word($word)) {
            'in review' => Phase::Waiting,
            'pending' => Phase::Moving,
            'delivered approval pending', 'partial delivered approval pending' => Phase::Handed,
            'cancelled approval pending' => Phase::Moving,
            'delivered' => Phase::Delivered,
            'partial delivered' => Phase::Part,
            'cancelled' => Phase::Back,
            'hold' => Phase::Held,
            'exceptional' => Phase::Lost,
            default => Phase::Unknown,
        }, $id, $code);
    }

    private function line(CourierAccount $account): PendingRequest
    {
        return Line::to((string) config('poshora.couriers.steadfast'), ['Api-Key' => $account->keys['api_key'], 'Secret-Key' => $account->keys['secret_key']]);
    }
}
