<?php

namespace App\Modules\Domains\Actions;

use App\Modules\Domains\Contracts\Dns;
use App\Modules\Domains\Contracts\DomainHost;
use App\Modules\Domains\Jobs\CloseOutside;
use App\Modules\Domains\LookupFailed;
use App\Modules\Domains\Models\Domain;
use App\Modules\Shops\Models\Shop;
use App\Support\Audit\AuditLog;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Looks where the domain points and moves it one step on.
 *
 * Every shop has its own target name, so pointing there is the proof that the
 * domain's owner chose this shop. Nothing is opened outside before that proof.
 */
final class CheckDomain
{
    public const DAYS = 7;

    /** One bad look is not enough to switch a live shop off. */
    public const MISSES = 3;

    public function __construct(
        private readonly Dns $dns,
        private readonly DomainHost $outside,
        private readonly AuditLog $audit,
    ) {}

    public function __invoke(Domain $domain, Shop $shop): void
    {
        try {
            $cname = $this->dns->cname($domain->host);
            $found = [
                'cname' => $cname,
                // An address but no record: the domain seller hides where it goes.
                'hidden' => $cname === null && $this->dns->addresses($domain->host) !== [],
                'bare' => $domain->bare === null ? [] : $this->dns->addresses($domain->bare),
            ];

            if ($cname !== $shop->domainTarget()) {
                $this->miss($domain, $found);

                return;
            }

            $id = $domain->outside_id ?? $this->open($domain);
            $ready = $id === null ? false : $this->outside->isReady($id);

            // The outside service lost it, so it is opened once more.
            if ($ready === null) {
                $id = $this->open($domain);
                $ready = $id !== null && $this->outside->isReady($id) === true;
            }
        } catch (Throwable $e) {
            // Somebody did not answer. That says nothing about the domain.
            if (! $e instanceof LookupFailed && ! $e instanceof LockTimeoutException) {
                report($e);
            }
            $this->save($domain, ['found' => [...$domain->found ?? [], 'trouble' => true], 'next_check_at' => now()->addMinutes(5)]);

            return;
        }

        $found['certificate'] = $ready;

        if ($domain->state === 'live' || ! $ready) {
            $this->save($domain, [
                'found' => $found, 'misses' => 0, 'checked_at' => now(),
                'next_check_at' => match (true) {
                    $domain->state !== 'live' => $this->nextLook($domain),
                    $ready => now()->addDay(),
                    default => now()->addHour(),
                },
            ]);

            return;
        }

        DB::transaction(function () use ($domain, $found): void {
            $saved = $this->save($domain, [
                'state' => 'live', 'reason' => null, 'found' => $found, 'misses' => 0,
                'live_at' => now(), 'checked_at' => now(), 'next_check_at' => now()->addDay(),
            ]);

            if ($saved) {
                $this->audit->write('domain.live', $domain, after: ['host' => $domain->host]);
            }
        });
    }

    private function open(Domain $domain): ?string
    {
        [$id, $kept] = Domain::turn($domain->host)->block(10, function () use ($domain): array {
            $id = $this->outside->open($domain->host);

            // Another shop loses the name only when this one really has it.
            $kept = DB::transaction(function () use ($domain, $id): bool {
                if (! $this->save($domain, ['outside_id' => $id])) {
                    return false;
                }
                DB::select('select claim_domain(?)', [$domain->id]);

                return true;
            });

            return [$id, $kept];
        });

        if (! $kept) {
            // Removed by the owner while we were asking.
            CloseOutside::dispatch($id, $domain->host);

            return null;
        }

        return $id;
    }

    /** @param array<string, mixed> $found */
    private function miss(Domain $domain, array $found): void
    {
        $misses = $domain->misses + 1;
        $over = $domain->state === 'live'
            ? $misses >= self::MISSES
            : $domain->started_at->lt(now()->subDays(self::DAYS));

        if (! $over) {
            $this->save($domain, [
                'found' => $found, 'misses' => $domain->state === 'live' ? $misses : 0, 'checked_at' => now(),
                'next_check_at' => $domain->state === 'live' ? now()->addHour() : $this->nextLook($domain),
            ]);

            return;
        }

        $was = $domain->state;
        $outside = $domain->outside_id;

        DB::transaction(function () use ($domain, $found, $was, $outside): void {
            $saved = $this->save($domain, [
                'state' => 'failed', 'reason' => $was === 'live' ? 'gone' : 'late', 'found' => $found,
                'outside_id' => null, 'checked_at' => now(), 'next_check_at' => null,
            ]);

            if ($saved && $was === 'live') {
                $this->audit->write('domain.lost', $domain, before: ['host' => $domain->host]);
            }
            if ($saved && $outside !== null) {
                CloseOutside::dispatch($outside, $domain->host)->afterCommit();
            }
        });
    }

    /**
     * Only if nobody changed the state meanwhile, so a slow check cannot undo
     * what a newer one, or the owner, did.
     *
     * @param  array<string, mixed>  $values
     */
    private function save(Domain $domain, array $values): bool
    {
        return DB::transaction(function () use ($domain, $values): bool {
            $row = Domain::query()->lockForUpdate()->find($domain->id);

            if ($row === null || $row->state !== $domain->getOriginal('state') || ! $row->started_at->equalTo($domain->started_at)) {
                return false;
            }

            return $domain->forceFill($values)->save();
        });
    }

    private function nextLook(Domain $domain): \DateTimeInterface
    {
        $age = $domain->started_at->diffInMinutes(now());

        return now()->addMinutes(match (true) {
            $age < 60 => 2,
            $age < 60 * 24 => 15,
            default => 60,
        });
    }
}
