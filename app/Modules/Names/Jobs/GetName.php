<?php

namespace App\Modules\Names\Jobs;

use App\Modules\Domains\Actions\AddDomain;
use App\Modules\Domains\Actions\CheckDomain;
use App\Modules\Domains\Models\Domain;
use App\Modules\Messages\OwnerSms;
use App\Modules\Names\Contracts\NameSeller;
use App\Modules\Names\Holder;
use App\Modules\Names\Models\BoughtName;
use App\Modules\Names\NameFailed;
use App\Modules\Names\Names;
use App\Modules\Plans\Models\Bill;
use App\Modules\Shops\Models\Shop;
use App\Support\Audit\AuditLog;
use App\Support\Money;
use App\Support\Tenancy\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Gets what a shop has paid: a name or another year of it. Then the name is sent to the shop.
 *
 * An answer can be lost on the way, and then nobody knows whether we have the name. So the
 * seller is always asked first if we hold it already, and only a sure "no" is followed by buying.
 */
final class GetName implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 90;

    /** Minutes to the next try. */
    private const WAITS = [1, 2, 5, 10, 30, 60];

    /** So long we try, then the money goes back. */
    private const HOURS = 24;

    /** @var array{string, array<string, string|int>}|null */
    private ?array $tell = null;

    /** Whether this try stands in the row already. */
    private bool $counted = false;

    /** @param bool $notThere a person has looked in our account there, and the name or the year is not in it */
    public function __construct(public readonly int $shopId, public readonly int $nameId, public readonly bool $notThere = false) {}

    public function handle(Tenant $tenant, NameSeller $seller, AuditLog $audit, OwnerSms $owner): void
    {
        $shop = Shop::query()->find($this->shopId);
        // Two workers at one name would buy it twice.
        $turn = Cache::lock("name:{$this->nameId}", 120);
        if ($shop === null || ! $turn->get()) {
            return;
        }

        try {
            $tenant->run($shop, function () use ($shop, $seller, $audit): void {
                $name = BoughtName::query()->find($this->nameId);
                if ($name?->state === 'no' && $name->next_try_at !== null) {
                    $this->missed($name);
                } elseif ($name?->state === 'waiting') {
                    $this->get($name, $seller, $audit, fn () => $this->bought($name, $seller));
                } elseif ($name?->renew_bill_id !== null) {
                    $this->get($name, $seller, $audit, fn () => $this->renewed($name, $seller));
                }
                $name?->refresh();
                if ($name?->state === 'ours' && $name->pointed_at === null && $name->renew_bill_id === null) {
                    $this->point($name, $shop, $seller);
                }
            });
        } finally {
            $turn->release();
        }
        $this->tell === null ?: $owner->send($shop, $this->tell[0], $this->tell[1]);
    }

    /** @param \Closure(): CarbonImmutable $how */
    private function get(BoughtName $name, NameSeller $seller, AuditLog $audit, \Closure $how): void
    {
        $again = $name->renew_bill_id !== null;
        try {
            $until = $this->notThere ? $this->seen($name, $seller) : $how();
        } catch (Throwable $e) {
            $e instanceof NameFailed ?: report($e);
            if ($e instanceof NameFailed && $e->sure()) {
                $this->give($name, $e->why, $audit);

                return;
            }
            Log::warning('A paid name is not got yet', ['name' => $name->id, 'tries' => $name->tries + 1, 'why' => $e instanceof NameFailed ? $e->why : 'fault']);
            $this->later($name);

            return;
        }

        DB::transaction(function () use ($name, $until, $again, $audit): void {
            DB::select('select name_got(?, ?)', [$name->id, $until->toDateString()]);
            $audit->write($again ? 'name.renewed' : 'name.bought', $name, after: ['name' => $name->name, 'until' => $until->toDateString()]);
        });
        // The tries begin anew with the way to the shop.
        $this->counted = false;
        $this->tell = [$again ? 'name_renewed' : 'name_got', ['name' => $name->name, 'day' => $until->format('j/n/Y')]];
    }

    private function bought(BoughtName $name, NameSeller $seller): CarbonImmutable
    {
        $until = $seller->held($name->name);
        if ($until !== null) {
            return $until;
        }
        $this->stopIfLate($name);
        $most = $this->ending($name)->most_first;
        $offer = $seller->look([$name->name])[$name->name] ?? null;
        if ($offer === null) {
            // After a try without an answer it may be us who took it, and their list is not up to date yet.
            throw new NameFailed($name->tries === 0 ? 'taken' : 'unsure');
        }

        if ($offer->first > $most || $offer->later > $this->ending($name)->most_later) {
            throw new NameFailed('dear');
        }
        // Written down before, because this process may die between buying and writing.
        $name->update(['tries' => $name->tries + 1]);
        $this->counted = true;

        return $seller->buy($name->name, Holder::from($name->holder), $most);
    }

    private function renewed(BoughtName $name, NameSeller $seller): CarbonImmutable
    {
        $until = $seller->held($name->name) ?? throw new NameFailed('left');
        // A try before this one has worked, only its answer was lost.
        if ($name->until_day !== null && $until->gt($name->until_day->copy()->addDays(300))) {
            return $until;
        }
        $this->stopIfLate($name);

        return $seller->renew($name->name, $this->ending($name)->most_later);
    }

    /** A person says that it is not there. Only when the seller does not know better. */
    private function seen(BoughtName $name, NameSeller $seller): CarbonImmutable
    {
        $year = $name->renew_bill_id !== null;
        try {
            $until = $seller->held($name->name);
        } catch (NameFailed $e) {
            throw $e->sure() ? $e : new NameFailed('taken');
        }
        if ($until !== null && (! $year || ($name->until_day !== null && $until->gt($name->until_day->copy()->addDays(300))))) {
            return $until;
        }

        throw new NameFailed($until === null && $year ? 'left' : 'taken');
    }

    /** The seller has just said that nothing was bought. After a day of it the money is not kept any longer. */
    private function stopIfLate(BoughtName $name): void
    {
        if ($name->tries > 0 && $name->paid_at?->lt(now()->subHours(self::HOURS))) {
            throw new NameFailed('taken');
        }
    }

    private function give(BoughtName $name, string $why, AuditLog $audit): void
    {
        $again = $name->renew_bill_id !== null;
        $sum = DB::transaction(function () use ($name, $why, $again, $audit): int {
            $sum = (int) DB::scalar('select name_not_got(?, ?)', [$name->id, $why]);
            $audit->write($again ? 'name.not_renewed' : 'name.not_bought', $name, after: ['name' => $name->name, 'why' => $why]);
            $why !== 'left' ?: DB::select('select name_gone(?)', [$name->id]);

            return $sum;
        });
        $this->tell = [$why === 'left' ? 'name_left' : ($again ? 'name_not_renewed' : 'name_not_got'), ['name' => $name->name, 'sum' => Money::show($sum)]];
    }

    /** Another shop had paid for it a moment before. Its money is in the balance already, only the owner does not know. */
    private function missed(BoughtName $name): void
    {
        $name->update(['next_try_at' => null]);
        $bill = Bill::query()->findOrFail($name->bill_id);
        $this->tell = ['name_not_got', ['name' => $name->name, 'sum' => Money::show($bill->amount + $bill->vat)]];
    }

    private function point(BoughtName $name, Shop $shop, NameSeller $seller): void
    {
        try {
            $ip = config('poshora.domains.bare_ip');
            $seller->point($name->name, $shop->domainTarget(), is_string($ip) && $ip !== '' ? $ip : null);
            $own = Domain::query()->first();
            // The owner has put another domain there meanwhile. That one stays.
            $own ??= app(AddDomain::class)($name->name);
            $name->update(['pointed_at' => now(), 'next_try_at' => null, 'tries' => 0]);
        } catch (Throwable $e) {
            $e instanceof NameFailed ?: report($e);
            $this->hasLeft($name, $seller) ? DB::select('select name_gone(?)', [$name->id]) : $this->later($name);

            return;
        }
        app(CheckDomain::class)($own, $shop);
    }

    /** It cannot be set, and it is old enough to have moved to another company. */
    private function hasLeft(BoughtName $name, NameSeller $seller): bool
    {
        try {
            return $name->movesFrom()?->isPast() === true && $seller->held($name->name) === null;
        } catch (NameFailed) {
            return false;
        }
    }

    private function later(BoughtName $name): void
    {
        $before = $name->tries - ($this->counted ? 1 : 0);
        $name->update(['tries' => min(30000, $before + 1), 'next_try_at' => now()->addMinutes(self::WAITS[min($before, count(self::WAITS) - 1)])]);
    }

    /** @return object{most_first: int, most_later: int} */
    private function ending(BoughtName $name): object
    {
        return Names::endings()[explode('.', $name->name)[1]] ?? throw new NameFailed('dear');
    }
}
