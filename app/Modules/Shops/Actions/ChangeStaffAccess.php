<?php

namespace App\Modules\Shops\Actions;

use App\Modules\Shops\Enums\Permission;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Member;
use App\Support\Audit\AuditLog;
use Illuminate\Support\Facades\DB;

final class ChangeStaffAccess
{
    public function __construct(private readonly AuditLog $audit) {}

    /** @param list<string> $allowed every permission that should be on */
    public function __invoke(Member $member, Role $role, array $allowed): void
    {
        abort_if($member->role === Role::Owner || $role === Role::Owner, 403);

        DB::transaction(function () use ($member, $role, $allowed): void {
            $member = Member::query()->lockForUpdate()->findOrFail($member->id);
            $before = $this->picture($member);

            $member->update(['role' => $role]);
            $member->adjustments()->delete();

            foreach (Permission::thatCanBeGiven() as $permission) {
                $on = in_array($permission->value, $allowed, true);

                if ($on !== $role->allows($permission)) {
                    $member->adjustments()->create(['permission' => $permission, 'allowed' => $on]);
                }
            }

            $this->audit->write('staff.access_changed', $member, $before, $this->picture($member->refresh()));
        });
    }

    /** @return array{name: string|null, role: string, on: list<string>} */
    private function picture(Member $member): array
    {
        return [
            'name' => $member->name,
            'role' => $member->role->value,
            'on' => array_values(array_map(fn (Permission $p) => $p->value, array_filter(
                Permission::thatCanBeGiven(),
                fn (Permission $p) => $member->adjustments->firstWhere('permission', $p)->allowed ?? $member->role->allows($p),
            ))),
        ];
    }
}
