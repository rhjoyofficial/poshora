<?php

namespace App\Modules\Accounts\Jobs;

use App\Modules\Accounts\Models\User;
use App\Modules\Accounts\Models\UserKey;
use App\Modules\Messages\Contracts\SmsSender;
use App\Support\Tenancy\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Somebody said that the second step of this person is lost. The person hears of it each day until it ends. */
final class WarnOfLoss implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 300;

    public function __construct(private readonly int $person, private readonly int $since) {}

    public function handle(Tenant $tenant, SmsSender $sms): void
    {
        $tenant->actAs($this->person);

        try {
            $user = User::query()->find($this->person);
            $lost = UserKey::query()->find($this->person)?->lost_at;

            // Stopped in the meantime, or stopped and asked again: that one has its own messages.
            if ($user !== null && $lost?->getTimestamp() === $this->since) {
                $sms->send($user->phone, trans('sms.second_losing', locale: $user->locale));
            }
        } finally {
            $tenant->actAs(null);
        }
    }
}
