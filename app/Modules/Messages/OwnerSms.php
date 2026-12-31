<?php

namespace App\Modules\Messages;

use App\Modules\Accounts\Models\User;
use App\Modules\Messages\Contracts\SmsSender;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use App\Support\Tenancy\Tenant;

/** An SMS of ours to the owner of a shop, in the language of that person. We pay for it. */
final class OwnerSms
{
    public function __construct(private readonly Tenant $tenant, private readonly SmsSender $sms) {}

    /** @param array<string, string|int> $fill */
    public function send(Shop $shop, string $text, array $fill = []): void
    {
        $owner = $this->tenant->run($shop, fn () => Member::query()->where('role', Role::Owner)->where('status', 'active')->value('user_id'));
        if ($owner === null) {
            return;
        }

        $this->tenant->actAs((int) $owner);
        try {
            $person = User::query()->whereKey($owner)->first();
            $person === null ?: $this->sms->send($person->phone, trans("sms.$text", $fill, $person->locale));
        } finally {
            $this->tenant->actAs(null);
        }
    }
}
