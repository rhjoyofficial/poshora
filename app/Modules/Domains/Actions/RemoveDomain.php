<?php

namespace App\Modules\Domains\Actions;

use App\Modules\Domains\Jobs\CloseOutside;
use App\Modules\Domains\Models\Domain;
use App\Support\Audit\AuditLog;
use Illuminate\Support\Facades\DB;

final class RemoveDomain
{
    public function __construct(private readonly AuditLog $audit) {}

    public function __invoke(Domain $domain): void
    {
        DB::transaction(function () use ($domain): void {
            // Read again under a lock: a check may be writing the outside id right now.
            $domain = Domain::query()->lockForUpdate()->findOrFail($domain->id);
            $domain->delete();
            $this->audit->write('domain.removed', $domain, before: ['host' => $domain->host]);

            // A name that was only typed was never opened by us. It may belong to
            // somebody else in the same zone, so it is left alone.
            if ($domain->went_outside) {
                CloseOutside::dispatch($domain->outside_id, $domain->host)->afterCommit();
            }
        });
    }
}
