<?php

namespace App\Modules\Writing;

use App\Modules\Writing\Models\Writing;
use App\Support\Tenancy\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** How often a shop may ask in a day, and what it cost. */
final class DayBook
{
    public const A_DAY = 20;

    /** Wishes in the chat are paid with credits. This only stops a machine that never stops asking. */
    private const WISHES = 200;

    /** Four pictures each, and failed ones count too. */
    private const LOGOS = 15;

    /** Failed ones are not counted for the seller, but they have an end too. */
    private const TRIES = 60;

    public function __construct(private readonly Tenant $tenant) {}

    public function left(): int
    {
        return max(0, min(self::A_DAY - $this->today(true), self::TRIES - $this->today(false)));
    }

    public function wishesLeft(): int
    {
        return max(0, self::WISHES - Writing::query()->where('created_at', '>', now()->subDay())->where('kind', 'design')->count());
    }

    public function logosLeft(): int
    {
        return max(0, self::LOGOS - Writing::query()->where('created_at', '>', now()->subDay())->where('kind', 'logo')->count());
    }

    public function begin(string $kind, int $personId): Writing
    {
        return DB::transaction(function () use ($kind, $personId): Writing {
            // Two people at once must not both take the last one.
            DB::select('select pg_advisory_xact_lock(7001, ?)', [$this->tenant->requireShopId() % 2_000_000_000]);
            $left = match ($kind) {
                'design' => $this->wishesLeft(),
                'logo' => $this->logosLeft(),
                default => $this->left(),
            };
            if ($left === 0) {
                throw ValidationException::withMessages(['writer' => __('writing.enough', ['count' => self::A_DAY])]);
            }

            return Writing::query()->create(['kind' => $kind, 'user_id' => $personId]);
        });
    }

    public function end(Writing $writing, bool $good, int $read, int $wrote): void
    {
        $writing->update(['state' => $good ? 'done' : 'failed', 'read' => $read, 'wrote' => $wrote]);
    }

    private function today(bool $good): int
    {
        return Writing::query()->where('created_at', '>', now()->subDay())->whereNotIn('kind', ['design', 'logo'])->when($good, fn ($query) => $query->where('state', '<>', 'failed'))->count();
    }
}
