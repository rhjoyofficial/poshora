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
 *
 * An answer can be old. So a name is taken from another shop only on the word of
 * the domain's own name servers, and a shop that lost one is looked at again: if
 * the loss was wrong, the name comes back by itself.
 */
final class CheckDomain
{
    public const DAYS = 7;

    /** One bad look is not enough to switch a live shop off. */
    public const MISSES = 3;

    /** Looks closer together than this count as one. */
    private const MISS_MINUTES = 20;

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

            $id = $domain->outside_id ?? $this->open($domain, $shop);
            $ready = $id === null ? false : $this->outside->isReady($id);

            // The outside service lost it, so it is opened once more.
            if ($ready === null) {
                $id = $this->open($domain, $shop);
                $ready = $id !== null && $this->outside->isReady($id) === true;
            }
        } catch (Throwable $e) {
            // Somebody did not answer. That says nothing about the domain.
            if (! $e instanceof LookupFailed && ! $e instanceof LockTimeoutException) {
                report($e);
            }
            $before = $domain->found ?? [];
            $found = [...$before, 'trouble' => true];

            // A name that the outside service refuses never gets better by itself.
            // One bad look alone does not end the wait; two in a row do.
            if ($domain->state !== 'live' && $this->tooLate($domain) && ($before['trouble'] ?? false)) {
                $this->giveUp($domain, $found, $domain->reason ?? match (true) {
                    $domain->outside_id !== null => 'certificate',
                    $e instanceof LookupFailed, $e instanceof LockTimeoutException => 'late',
                    default => 'refused',
                });

                return;
            }
            $this->save($domain, ['found' => $found, 'next_check_at' => $domain->state === 'live' ? now()->addMinutes(5) : $this->nextLook($domain)]);

            return;
        }

        $found['certificate'] = $ready;

        // The record is right but the certificate never came, for example because
        // the domain allows certificates from one other company only. Without an id
        // the domain's own servers never agreed, so it did not get that far.
        if ($domain->state !== 'live' && ! $ready && $this->tooLate($domain)) {
            $this->giveUp($domain, $found, $id === null ? 'late' : 'certificate');

            return;
        }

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

    /** Null if the name does not go to this shop after all. */
    private function open(Domain $domain, Shop $shop): ?string
    {
        [$id, $kept] = Domain::turn($domain->host)->block(10, function () use ($domain, $shop): array {
            // Looked at again, because waiting for the turn took time.
            $seen = DB::scalar('select domain_is_held(?)', [$domain->id])
                ? $this->dns->settled($domain->host)
                : $this->dns->cname($domain->host);

            if ($seen !== $shop->domainTarget()) {
                return [null, true];
            }

            // Written down first. If the server stops in the middle, we still know
            // that this name may be open outside because of us.
            if (! $this->save($domain, ['went_outside' => true])) {
                return [null, true];
            }

            $id = $this->outside->open($domain->host);

            // Another shop loses the name only when this one really has it.
            $kept = DB::transaction(function () use ($domain, $id): bool {
                if (! $this->save($domain, ['outside_id' => $id, ...$domain->state === 'failed' ? ['state' => 'waiting', 'reason' => null] : []])) {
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
        $live = $domain->state === 'live';
        // The owner can press "look now" many times, and a queue can catch up all at once.
        $counts = $domain->misses === 0 || $domain->missed_at === null || $domain->missed_at->lte(now()->subMinutes(self::MISS_MINUTES));
        $misses = $live ? $domain->misses + ($counts ? 1 : 0) : 0;

        if ($live ? $misses >= self::MISSES : $this->tooLate($domain)) {
            $this->giveUp($domain, $found, $live ? 'gone' : $domain->reason ?? 'late');

            return;
        }

        $this->save($domain, [
            'found' => $found, 'misses' => $misses, 'checked_at' => now(),
            'missed_at' => $counts ? now() : $domain->missed_at,
            'next_check_at' => $live ? now()->addHour() : $this->nextLook($domain),
        ]);
    }

    private function tooLate(Domain $domain): bool
    {
        return $domain->started_at->lt(now()->subDays(self::DAYS));
    }

    /** @param array<string, mixed> $found */
    private function giveUp(Domain $domain, array $found, string $reason): void
    {
        $was = $domain->state;
        $outside = $domain->outside_id;

        DB::transaction(function () use ($domain, $found, $reason, $was, $outside): void {
            $saved = $this->save($domain, [
                'state' => 'failed', 'reason' => $reason, 'found' => $found, 'misses' => 0,
                'outside_id' => null, 'checked_at' => now(),
                // It worked once, so it may come back. Looked at for another seven days.
                ...$was === 'live' ? ['started_at' => now(), 'next_check_at' => now()->addMinutes(5)] : ['next_check_at' => null],
            ]);

            if ($saved && $was === 'live') {
                $this->audit->write('domain.lost', $domain, before: ['host' => $domain->host]);
            }
            if ($saved && ($outside !== null || $domain->went_outside)) {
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
