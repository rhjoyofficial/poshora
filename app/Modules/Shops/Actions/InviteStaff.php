<?php

namespace App\Modules\Shops\Actions;

use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Member;
use App\Support\Audit\AuditLog;
use App\Support\Counter;
use App\Support\Tenancy\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class InviteStaff
{
    private const DAYS_AFTER_NO = 30;

    private const A_DAY = 30;

    public function __construct(private readonly AuditLog $audit, private readonly Tenant $tenant) {}

    public function __invoke(string $name, string $phone, Role $role): Member
    {
        abort_if($role === Role::Owner, 403);
        // Three people who do not know this shop are no mistake any more.
        if (DB::scalar('select count(*) from reported_shops() where shop_id = current_shop()') > 0) {
            throw ValidationException::withMessages(['phone' => __('staff.reported')]);
        }
        if (Counter::hit('invites:'.$this->tenant->requireShopId(), 86400) > self::A_DAY) {
            throw ValidationException::withMessages(['phone' => __('staff.too_many')]);
        }

        return DB::transaction(function () use ($name, $phone, $role): Member {
            $member = Member::query()->where('phone', $phone)->lockForUpdate()->first();

            if ($member !== null && $member->status !== 'removed') {
                throw ValidationException::withMessages(['phone' => __('staff.already_here')]);
            }

            if ($member !== null) {
                $this->respectANo($member);
            }

            // Somebody who comes back starts clean: old extra rights are dropped
            // and they confirm the phone again.
            $member?->adjustments()->delete();
            $member ??= new Member(['phone' => $phone]);
            $member->fill(['name' => $name, 'role' => $role, 'status' => 'invited', 'user_id' => null, 'joined_at' => null])->save();

            $this->audit->write('staff.invited', $member, after: ['name' => $name, 'phone' => $phone, 'role' => $role->value]);

            return $member;
        });
    }

    /** After one no the shop may ask once more, later. After two it may not. */
    private function respectANo(Member $member): void
    {
        $again = $member->declined_at?->addDays(self::DAYS_AFTER_NO);

        if ($member->times_declined >= 2) {
            throw ValidationException::withMessages(['phone' => __('staff.said_no_twice')]);
        }

        if ($again !== null && $again->isFuture()) {
            throw ValidationException::withMessages(['phone' => __('staff.said_no', ['days' => (int) ceil(now()->diffInDays($again))])]);
        }
    }
}
