<?php

namespace App\Modules\Couriers\Outside;

use App\Modules\Couriers\Booking;
use App\Modules\Couriers\Contracts\Courier;
use App\Modules\Couriers\CourierFailed;
use App\Modules\Couriers\Enums\Phase;
use App\Modules\Couriers\Models\CourierAccount;
use App\Modules\Couriers\Models\Parcel;
use App\Modules\Couriers\Said;
use Closure;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;

final class Pathao implements Courier
{
    private const FIELDS = [
        'recipient_name' => 'name', 'recipient_phone' => 'phone', 'recipient_address' => 'address', 'amount_to_collect' => 'collect',
        'item_weight' => 'weight', 'special_instruction' => 'note', 'store_id' => 'place', 'recipient_secondary_phone' => 'phone2',
    ];

    public function check(CourierAccount $account): array
    {
        Cache::forget($this->pass($account));
        $body = $this->call($account, fn (PendingRequest $line) => $line->get('aladdin/api/v1/stores'), aboutKeys: true);
        $rows = $body['data']['data'] ?? $body['data'] ?? [];

        return Places::read($rows, 'store_id', ['store_name', 'name']);
    }

    public function book(CourierAccount $account, Booking $booking): Said
    {
        $body = $this->call($account, fn (PendingRequest $line) => $line->post('aladdin/api/v1/orders', array_filter([
            'store_id' => (int) $account->place, 'merchant_order_id' => $booking->ref,
            'recipient_name' => $booking->name, 'recipient_phone' => $booking->phone, 'recipient_secondary_phone' => $booking->phone2, 'recipient_address' => $booking->address,
            'delivery_type' => 48, 'item_type' => 2, 'item_quantity' => $booking->pieces,
            'item_weight' => max(0.5, round($booking->weight / 1000, 2)), 'amount_to_collect' => $booking->taka(),
            'special_instruction' => $booking->note, 'item_description' => $booking->goods,
        ], fn ($value) => $value !== null)), takes: true);

        $data = is_array($body['data'] ?? null) ? $body['data'] : [];
        $id = Line::sign($data['consignment_id'] ?? null) ?? throw new CourierFailed('unsure');

        return $this->said($data['order_status'] ?? 'Pending', $id, Line::poisha($data['delivery_fee'] ?? null));
    }

    public function ask(CourierAccount $account, Parcel $parcel): ?Said
    {
        if ($parcel->outside_id === null) {
            return null;
        }
        $body = $this->call($account, fn (PendingRequest $line) => $line->get('aladdin/api/v1/orders/'.rawurlencode((string) $parcel->outside_id).'/info'));
        $data = is_array($body['data'] ?? null) ? $body['data'] : [];

        return $body === null ? null : $this->said($data['order_status_slug'] ?? $data['order_status'] ?? null, null, Line::poisha($data['delivery_fee'] ?? null));
    }

    public function cancel(CourierAccount $account, Parcel $parcel): void
    {
        $this->call($account, fn (PendingRequest $line) => $line->post('aladdin/api/v1/orders/'.rawurlencode((string) $parcel->outside_id).'/cancel'), takes: true);
    }

    public function areas(CourierAccount $account, string $search): array
    {
        // They work the area out from the address by themselves.
        return [];
    }

    private function said(mixed $status, ?string $id = null, ?int $charge = null): Said
    {
        $word = Line::sign($status) ?? throw new CourierFailed($id === null ? 'away' : 'unsure');

        return new Said($word, match (Line::word($word)) {
            'pending', 'pickup requested', 'assigned for pickup', 'pickup failed' => Phase::Waiting,
            'picked', 'at the sorting hub', 'in transit', 'received at last mile hub', 'assigned for delivery', 'delivery failed' => Phase::Moving,
            'delivered', 'payment invoice', 'paid' => Phase::Delivered,
            'partial delivery', 'partial delivered', 'exchange', 'exchanged' => Phase::Part,
            'return', 'returned', 'paid return', 'pickup cancelled', 'pickup cancel', 'cancelled' => Phase::Back,
            'on hold', 'hold' => Phase::Held,
            'lost', 'damaged' => Phase::Lost,
            default => Phase::Unknown,
        }, $id, $id, $charge);
    }

    /**
     * @param  Closure(PendingRequest): Response  $work
     * @return array<mixed>|null
     */
    private function call(CourierAccount $account, Closure $work, bool $takes = false, bool $aboutKeys = false): ?array
    {
        $line = fn (): PendingRequest => Line::to((string) config('poshora.couriers.pathao'))->withToken($this->token($account));
        $wasKept = Cache::has($this->pass($account));

        try {
            return Line::answer(fn () => $work($line()), $takes, self::FIELDS, $aboutKeys);
        } catch (CourierFailed $e) {
            // The pass may simply be old. A new one is asked for once, and nothing was taken with the old one.
            // A pass that was given a moment ago is not old, and a second sign-in would only count against the shop.
            if ($e->why === 'keys') {
                Cache::forget($this->pass($account));
            }
            if ($e->why !== 'keys' || ! $wasKept) {
                throw $e;
            }
        }

        return Line::answer(fn () => $work($line()), $takes, self::FIELDS, $aboutKeys);
    }

    private function token(CourierAccount $account): string
    {
        $kept = Cache::get($this->pass($account));
        if (is_string($kept)) {
            return Crypt::decryptString($kept);
        }

        try {
            $body = Line::answer(fn () => Line::to((string) config('poshora.couriers.pathao'))->post('aladdin/api/v1/issue-token', [
                ...array_intersect_key($account->keys, array_flip(['client_id', 'client_secret', 'username', 'password'])), 'grant_type' => 'password',
            ]), aboutKeys: true);
        } catch (CourierFailed $e) {
            throw $e->why === 'refused' ? new CourierFailed('keys') : $e;
        }

        $token = $body['access_token'] ?? null;
        if (! is_string($token) || $token === '') {
            throw new CourierFailed('away');
        }
        $lasts = is_numeric($body['expires_in'] ?? null) ? (int) $body['expires_in'] : 3600;
        // Kept locked, and never longer than a day.
        Cache::put($this->pass($account), Crypt::encryptString($token), max(60, min($lasts - 300, 86400)));

        return $token;
    }

    private function pass(CourierAccount $account): string
    {
        return "courier-pass:{$account->id}:".substr($account->door_hash, 0, 12).":{$account->key_end}";
    }
}
