<?php

namespace App\Modules\Plans\Jobs;

use App\Modules\Messages\OwnerSms;
use App\Modules\Plans\Room;
use App\Modules\Shops\Models\Shop;
use App\Support\Tenancy\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Tells the owner by SMS, once each: a paid time ends soon, too many orders, no new orders any more. */
final class WarnOfPlan implements ShouldQueue
{
    use Queueable;

    // Perhaps it went out before the fault, and a second one costs money too.
    public int $tries = 1;

    public function __construct(public readonly int $shopId)
    {
        $this->onQueue('messages');
    }

    public function handle(Tenant $tenant, OwnerSms $owner): void
    {
        $shop = Shop::query()->find($this->shopId);
        if ($shop === null || $shop->status === 'closed') {
            return;
        }
        $text = $tenant->run($shop, fn () => $this->text());
        $text === null ?: $owner->send($shop, $text[0], $text[1]);
    }

    /** @return array{string, array<string, string|int>}|null */
    private function text(): ?array
    {
        $room = Room::now();
        $state = $room->state();
        $month = now('Asia/Dhaka')->format('Y-m ').$room->plan;
        $said = fn (string $kind): bool => (bool) DB::scalar('select plan_told(?, ?, ?)', [$kind, $month, now()->toIso8601String()]);
        if ($room->overAt === null && ($said('over') || $said('crossed'))) {
            // Put right. If it happens again in this month there is one more word and one more week, and no third.
            $this->first('under', $month);
        }
        if (! in_array($state, ['ending', 'over', 'stopped'], true)) {
            return null;
        }
        $new = $this->first($state, $state === 'ending' ? (string) $room->untilDay : $month.($said('under') ? ' 2' : ''));
        $day = $state === 'ending' ? Carbon::parse((string) $room->untilDay) : $room->stopsAt()?->copy()->setTimezone('Asia/Dhaka');

        // Shops without a paid plan share the free orders, and the owner hears of it once for all of them.
        $text = "plan_$state".($room->shops > 1 && $state !== 'ending' ? '_all' : '');

        return $new ? [$text, ['day' => $day?->format('j/n') ?? '', 'used' => $room->used, 'most' => $room->most ?? 0]] : null;
    }

    private function first(string $kind, string $about): bool
    {
        return (bool) DB::scalar('select plan_tell(?, ?, ?)', [$kind, $about, now()->toIso8601String()]);
    }
}
