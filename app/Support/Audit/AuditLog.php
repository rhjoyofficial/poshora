<?php

namespace App\Support\Audit;

use App\Modules\Accounts\Models\User;
use App\Modules\Shops\Models\Member;
use App\Support\Tenancy\Tenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/** Append only. The website has no right to change or delete a line. */
final class AuditLog
{
    public function __construct(private readonly Tenant $tenant) {}

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    public function write(string $action, ?Model $subject = null, ?array $before = null, ?array $after = null): void
    {
        // A plain insert on purpose: asking for the new id back would need the
        // right to read the line, which sign-in events without a shop do not have.
        // Who and when are stamped by the database.
        $seat = $this->tenant->seat() ?? request()->attributes->get('member');
        $person = Auth::user();

        DB::table('audit_entries')->insert([
            'shop_id' => $this->tenant->shopId(),
            'by_name' => $seat instanceof Member ? $seat->name : ($person instanceof User ? $person->name : null),
            'action' => $action,
            'subject_type' => $subject?->getTable(),
            'subject_id' => $subject?->getKey(),
            'before' => $before === null ? null : json_encode($before, JSON_THROW_ON_ERROR),
            'after' => $after === null ? null : json_encode($after, JSON_THROW_ON_ERROR),
            'ip' => request()->ip(),
        ]);
    }
}
