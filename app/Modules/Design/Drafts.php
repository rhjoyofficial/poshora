<?php

namespace App\Modules\Design;

use App\Modules\Design\Models\Add;
use App\Modules\Design\Models\Offer;
use App\Modules\Design\Models\Turn;
use App\Modules\Design\Models\Version;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Shops\Models\Member;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * The draft of a shop: a row of turns, each with the whole design after it. Going one
 * back means that the turn before it counts again, so it is exactly what it was.
 *
 * @phpstan-import-type Photo from Design
 */
final class Drafts
{
    public function __construct(private readonly LiveDesign $live, private readonly Steps $steps) {}

    /** The draft, or what is live when there is none. */
    public function now(): Design
    {
        $turn = Turn::withDraft();

        return $turn === null ? $this->live->now() : Design::read((array) $turn->draft);
    }

    /**
     * A change by hand.
     *
     * @param  array<string, mixed>  $step
     * @param  Photo|null  $photo
     *
     * @throws DesignRefused
     */
    public function hand(Member $by, array $step, ?array $photo, int $seen): Turn
    {
        return $this->add($by, 'hand', $seen, fn (Design $draft) => $this->steps->take($draft, $step, $photo));
    }

    /** An older design comes back as the draft. It goes live only when somebody says so. */
    public function back(Member $by, Version $version, int $seen): Turn
    {
        return $this->add($by, 'back', $seen, fn () => Design::read($version->design));
    }

    public function undo(int $seen): void
    {
        DB::transaction(function () use ($seen): void {
            $this->alone($seen);
            $turn = Turn::withDraft() ?? throw new DesignRefused('no_draft');
            $turn->update(['state' => 'undone']);
            // A price or a product that was asked for in the same sentence is taken back with it.
            Offer::query()->where('turn_id', $turn->id)->where('state', 'open')->update(['state' => 'left']);
            Add::query()->where('turn_id', $turn->id)->where('state', 'open')->update(['state' => 'left']);
        });
    }

    /**
     * One person at a time, and only on top of the draft that this person was looking at.
     *
     * @param  int  $seen  the turn with that draft, 0 when there was none
     */
    public function alone(int $seen): void
    {
        ShopFront::query()->lockForUpdate()->firstOrFail();
        if (Turn::busy()) {
            throw new DesignRefused('busy');
        }
        if ((Turn::withDraft()->id ?? 0) !== $seen) {
            throw new DesignRefused('draft_moved');
        }
    }

    /** What was live when the draft began. It stays the same for all turns of one draft. */
    public function base(): string
    {
        return Turn::withDraft()->base ?? $this->live->now()->sign();
    }

    /** @param Closure(Design): Design $change */
    private function add(Member $by, string $way, int $seen, Closure $change): Turn
    {
        return DB::transaction(function () use ($by, $way, $seen, $change): Turn {
            $this->alone($seen);

            return Turn::query()->create([
                'user_id' => (int) $by->user_id, 'by_name' => (string) $by->name, 'way' => $way, 'state' => 'done', 'ended_at' => now(),
                'base' => $this->base(), 'draft' => $change($this->now())->kept(),
            ]);
        });
    }
}
