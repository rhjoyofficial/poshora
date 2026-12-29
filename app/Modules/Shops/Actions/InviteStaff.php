<?php

namespace App\Modules\Shops\Actions;

use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Member;
use App\Support\Audit\AuditLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class InviteStaff
{
    public function __construct(private readonly AuditLog $audit) {}

    public function __invoke(string $name, string $phone, Role $role): Member
    {
        abort_if($role === Role::Owner, 403);

        return DB::transaction(function () use ($name, $phone, $role): Member {
            $member = Member::query()->where('phone', $phone)->lockForUpdate()->first();

            if ($member !== null && $member->status !== 'removed') {
                throw ValidationException::withMessages(['phone' => __('staff.already_here')]);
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
}
