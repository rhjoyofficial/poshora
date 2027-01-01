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
     * @return bool false if there is no room for more words from this number
     */
    public function __invoke(array $asked): bool
    {
        return DB::transaction(function () use ($asked): bool {
            $day = $asked['day'] ?? Carbon::now('Asia/Dhaka')->format('Y-m-d');
            $new = ['shop_id' => $this->tenant->requireShopId(), 'for_day' => $day, 'created_at' => now(), 'updated_at' => now()] + $asked;
            // Waits for another one of the same number that is being written now.
            $news = Booking::query()->insertOrIgnore($new) > 0 ? true : $this->again($asked, $day);
            if ($news !== true) {
                return $news === false;
            }
            TellOfBooking::dispatch($this->tenant->requireShopId(), (int) Booking::query()->where('phone', $asked['phone'])->where('for_day', $day)->value('id'));

            return true;
        });
    }

    /**
     * The first words are never written over: whoever knows a number could change what somebody else asked for.
     *
     * @param  array<string, string|int|null>  $asked
     * @return bool|null whether there is something new to tell, null if it could not be kept
     */
    private function again(array $asked, string $day): ?bool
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
        if (count($there->again) >= Booking::AGAIN) {
            return null;
        }
        $told = ! $there->wrote_again;
        $there->update([
            'wrote_again' => true,
            'again' => [...$there->again, array_combine(self::SAID, $words($asked)) + ['at' => now()->toIso8601String()]],
            // Somebody who did not come or was here may come after all.
            'state' => in_array($there->state, ['done', 'not_coming'], true) ? 'new' : $there->state,
        ]);

        return $told;
    }
}
