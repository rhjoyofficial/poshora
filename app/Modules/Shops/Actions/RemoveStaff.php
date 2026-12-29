<?php

namespace App\Modules\Shops\Actions;

use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Member;
use App\Support\Audit\AuditLog;
use Illuminate\Support\Facades\DB;

/** The seat is closed, not deleted, so old records still show who did what. */
final class RemoveStaff
{
    public function __construct(private readonly AuditLog $audit) {}

    public function __invoke(Member $member): void
    {
        abort_if($member->role === Role::Owner, 403);

        DB::transaction(function () use ($member): void {
            $member->update(['status' => 'removed', 'user_id' => null]);
            $this->audit->write('staff.removed', $member, before: ['name' => $member->name, 'role' => $member->role->value]);
        });
    }
}
