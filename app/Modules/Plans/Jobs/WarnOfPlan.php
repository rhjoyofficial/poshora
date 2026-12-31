<?php

namespace App\Modules\Plans\Jobs;

use App\Modules\Accounts\Models\User;
use App\Modules\Messages\Contracts\SmsSender;
use App\Modules\Plans\Room;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Member;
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

    public function handle(Tenant $tenant, SmsSender $sms): void
    {
        $shop = Shop::query()->find($this->shopId);
        if ($shop === null || $shop->status === 'closed') {
            return;
        }
        [$text, $owner] = $tenant->run($shop, fn () => [$this->text(), Member::query()->where('role', Role::Owner)->where('status', 'active')->value('user_id')]);
        if ($text === null || $owner === null) {
            return;
        }

        $tenant->actAs((int) $owner);
        try {
            $person = User::query()->whereKey($owner)->first();
            $person === null ?: $sms->send($person->phone, trans($text[0], $text[1], $person->locale));
        } finally {
            $tenant->actAs(null);
        }
    }

    /** @return array{string, array<string, string|int>}|null */
    private function text(): ?array
    {
        $room = Room::now();
        $state = $room->state();
        if (! in_array($state, ['ending', 'over', 'stopped'], true)) {
            return null;
        }
        $about = $state === 'ending' ? (string) $room->untilDay : now('Asia/Dhaka')->format('Y-m ').$room->plan;
        $new = DB::table('plan_warnings')->insertOrIgnore(['shop_id' => $this->shopId, 'kind' => $state, 'about' => $about, 'created_at' => now()]) === 1;
        $day = $state === 'ending' ? Carbon::parse((string) $room->untilDay) : $room->stopsAt()?->copy()->setTimezone('Asia/Dhaka');

        return $new ? ["sms.plan_$state", ['day' => $day?->format('j/n') ?? '', 'used' => $room->used, 'most' => $room->most ?? 0]] : null;
    }
}
