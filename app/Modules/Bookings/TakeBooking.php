<?php

namespace App\Modules\Bookings;

use App\Modules\Bookings\Jobs\TellOfBooking;
use App\Support\Tenancy\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Writes down what a visitor asked for. The same form sent twice, and the same number for the same day, are one line. */
final class TakeBooking
{
    private const SAID = ['name', 'day', 'at_time', 'people', 'message'];

    public function __construct(private readonly Tenant $tenant) {}

    /**
     * @param  array{title: string, name: string, phone: string, day: string|null, at_time: string|null, people: int|null, message: string|null}  $asked
     */
    public function __invoke(array $asked): void
    {
        DB::transaction(function () use ($asked): void {
            $day = $asked['day'] ?? Carbon::now('Asia/Dhaka')->format('Y-m-d');
            $new = ['shop_id' => $this->tenant->requireShopId(), 'for_day' => $day, 'created_at' => now(), 'updated_at' => now()] + $asked;
            // Waits for another one of the same number that is being written now.
            if (Booking::query()->insertOrIgnore($new) === 0 && ! $this->again($asked, $day)) {
                return;
            }
            TellOfBooking::dispatch($this->tenant->requireShopId(), (int) Booking::query()->where('phone', $asked['phone'])->where('for_day', $day)->value('id'));
        });
    }

    /**
     * The first words are never written over: whoever knows a number could change what somebody else asked for.
     *
     * @param  array<string, string|int|null>  $asked
     * @return bool whether there is something new to tell
     */
    private function again(array $asked, string $day): bool
    {
        $there = Booking::query()->where('phone', $asked['phone'])->where('for_day', $day)->lockForUpdate()->first();
        if ($there === null) {
            return false;
        }
        $words = fn (array $one): array => array_map(fn (string $what) => $one[$what] ?? null, self::SAID);
        $first = [...$there->only(self::SAID), 'at_time' => $there->at_time === null ? null : substr($there->at_time, 0, 5)];
        if (in_array($words($asked), array_map($words, [$first, ...$there->again]), true)) {
            return false;
        }
        $told = ! $there->wrote_again;
        $room = count($there->again) < Booking::AGAIN;
        $there->update([
            'wrote_again' => true,
            'again' => $room ? [...$there->again, array_combine(self::SAID, $words($asked)) + ['at' => now()->toIso8601String()]] : $there->again,
            'not_kept' => $there->not_kept + ($room ? 0 : 1),
            // Somebody who did not come or was here may come after all.
            'state' => in_array($there->state, ['done', 'not_coming'], true) ? 'new' : $there->state,
        ]);

        return $told;
    }
}
