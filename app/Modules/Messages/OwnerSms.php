<?php

namespace App\Modules\Messages;

use App\Modules\Accounts\Models\User;
use App\Modules\Messages\Contracts\SmsSender;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use App\Support\Counter;
use App\Support\Tenancy\Tenant;

/** An SMS of ours to the owner of a shop, in the language of that person. We pay for it, so each day has an end. */
final class OwnerSms
{
    /** Over all shops of the person. */
    public const A_DAY = 40;

    /**
     * Warnings that somebody at an open computer may be changing where the money goes have places of their own, each kind
     * for itself, so nobody can use them up with other messages first. The last of the day says that there were many.
     */
    public const WARNINGS_A_DAY = 10;

    // What strangers can set off is counted by itself too, or they could use up the places of our own news.

    public function __construct(private readonly Tenant $tenant, private readonly SmsSender $sms) {}

    /** @param array<string, string|int> $fill */
    public function send(Shop $shop, string $text, array $fill = [], bool $warning = false, bool $byStranger = false): void
    {
        $owner = $this->tenant->run($shop, fn () => Member::query()->where('role', Role::Owner)->where('status', 'active')->value('user_id'));
        if ($owner === null) {
            return;
        }
        $most = $warning ? self::WARNINGS_A_DAY : self::A_DAY;
        $many = Counter::hit('owner-sms:'.($warning ? $text : ($byStranger ? 'strangers' : 'usual')).":$owner:".now('Asia/Dhaka')->format('Y-m-d'), 86400);
        if ($many > $most) {
            return;
        }
        if ($warning && $many === $most) {
            [$text, $fill] = ['many_warnings', ['shop' => $shop->slug]];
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
