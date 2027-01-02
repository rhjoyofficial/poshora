<?php

namespace App\Modules\Bookings\Jobs;

use App\Modules\Bookings\Booking;
use App\Modules\Messages\OwnerSms;
use App\Modules\Shops\Models\Shop;
use App\Support\Counter;
use App\Support\Phone;
use App\Support\Tenancy\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;

/** An SMS to the owner that somebody asks for a table or an appointment. We pay for it, so it ends after a number of them each day. */
final class TellOfBooking implements ShouldQueue
{
    use Queueable;

    public const A_DAY = 20;

    public int $tries = 1;

    /** @param int|null $bookingId null: those that came at night */
    public function __construct(public readonly int $shopId, public readonly ?int $bookingId)
    {
        $this->onQueue('messages');
        $this->afterCommit();
    }

    public function handle(OwnerSms $owner, Tenant $tenant): void
    {
        $shop = Shop::query()->find($this->shopId);
        if ($shop === null) {
            return;
        }
        $fill = ['shop' => $shop->slug];
        if ($this->bookingId === null) {
            $owner->send($shop, 'booking_many', $fill, byStranger: true);

            return;
        }

        $now = Carbon::now('Asia/Dhaka');
        if ($now->hour >= 22 || $now->hour < 8) {
            $morning = $now->copy()->addHours($now->hour >= 22 ? 24 : 0)->setTime(8, 5);
            // The first of the night asks for one SMS in the morning.
            if (Counter::hit("bookings-night:$shop->id:".$morning->format('Y-m-d'), 86400) === 1) {
                self::dispatch($shop->id, null)->delay($morning);
            }

            return;
        }

        $told = Counter::hit("bookings-told:$shop->id:".$now->format('Y-m-d'), 86400);
        if ($told > self::A_DAY) {
            $told > self::A_DAY + 1 ?: $owner->send($shop, 'booking_many', $fill, byStranger: true);

            return;
        }
        $one = $tenant->run($shop, fn () => Booking::query()->find($this->bookingId));
        if ($one !== null) {
            // Never the name or the message: a stranger has typed them.
            $when = trim(($one->day === null ? '' : Carbon::parse($one->day)->format('d/m/Y')).' '.($one->at_time === null ? '' : Carbon::parse($one->at_time)->format('g:i A')));
            $owner->send($shop, $when === '' ? 'booking' : 'booking_when', $fill + ['phone' => Phone::local($one->phone), 'when' => $when], byStranger: true);
        }
    }
}
