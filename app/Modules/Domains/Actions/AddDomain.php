<?php

namespace App\Modules\Domains\Actions;

use App\Modules\Domains\Models\Domain;
use App\Modules\Domains\OwnDomain;
use App\Support\Audit\AuditLog;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Nothing is taken here. Another shop may type the same name, and we do not say
 * so: the name goes to the shop it really points to.
 */
final class AddDomain
{
    public function __construct(private readonly AuditLog $audit) {}

    public function __invoke(string $typed): Domain
    {
        $own = OwnDomain::read($typed) ?? throw ValidationException::withMessages(['domain' => __('domains.wrong')]);

        try {
            return DB::transaction(function () use ($own): Domain {
                $domain = Domain::query()->create([
                    'host' => $own->host, 'bare' => $own->bare, 'state' => 'waiting',
                    'started_at' => now(), 'next_check_at' => now()->addMinutes(2),
                ])->refresh();
                $this->audit->write('domain.added', $domain, after: ['host' => $domain->host]);

                return $domain;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['domain' => __('domains.one_only')]);
        }
    }
}
