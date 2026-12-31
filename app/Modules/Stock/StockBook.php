<?php

namespace App\Modules\Stock;

use App\Modules\Shops\Models\Member;
use App\Modules\Stock\Enums\Kind;
use App\Modules\Stock\Models\Hold;
use App\Modules\Stock\Models\Level;
use App\Modules\Stock\Models\Move;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The only door to stock. Orders, purchases and returns come through here.
 *
 * The numbers themselves are kept by the database: it locks the variant, checks
 * and changes the level in the same step as it writes the line.
 */
final class StockBook
{
    /**
     * @param  array{string, int}|null  $ref  what caused it, such as ['order', 12]
     * @param  int|null  $unitCost  poisha for one piece, for goods coming in
     * @param  int|null  $seen  the number in the book that the counting person saw
     * @param  int|null  $totalCost  poisha for all pieces together, so that nothing is lost in a division
     *
     * @throws StockRefused
     */
    public function move(int $variantId, Kind $kind, int $change, ?int $unitCost = null, ?string $note = null, ?array $ref = null, ?int $seen = null, ?int $totalCost = null): Move
    {
        return $this->write($variantId, [
            'kind' => $kind->value, 'change' => $change, 'unit_cost' => $unitCost, 'total_cost' => $totalCost,
            'note' => $note, 'ref_type' => $ref[0] ?? null, 'ref_id' => $ref[1] ?? null, 'seen' => $seen,
        ]);
    }

    /** The person counted. Even an equal number is written down, as proof of the look. */
    public function count(int $variantId, int $seen, int $found, Kind $why): Move
    {
        $why = match (true) {
            $found < $seen => $why,
            // The very first number is where the book begins, not a mistake put right.
            $seen === 0 && ! Level::query()->findOrFail($variantId)->counted => Kind::Opening,
            default => Kind::Corrected,
        };

        return $this->move($variantId, $why, $found - $seen, seen: $seen);
    }

    /**
     * Sizes where the number was right. One statement for many, because a full shelf has thousands of them.
     *
     * @param  list<int>  $variantIds
     * @param  array{string, int}  $ref
     */
    public function looked(array $variantIds, array $ref): void
    {
        sort($variantIds);
        $seat = request()->attributes->get('member');
        foreach (array_chunk($variantIds, 250) as $some) {
            for ($try = 1; ; $try++) {
                try {
                    DB::transaction(fn () => DB::table('stock_moves')->insertUsing(
                        ['shop_id', 'variant_id', 'by_name', 'kind', 'change', 'ref_type', 'ref_id', 'seen'],
                        Level::query()->toBase()->whereIn('variant_id', $some)->orderBy('variant_id')
                            ->selectRaw("shop_id, variant_id, ?::text, case when not counted and on_hand = 0 then 'opening' else 'corrected' end, 0, ?::text, ?::bigint, on_hand", [$seat instanceof Member ? $seat->name : null, ...$ref]),
                    ));

                    break;
                } catch (QueryException $e) {
                    // A parcel left in this very moment. The look was right all the same.
                    $e->getCode() === 'PS002' && $try < 5 ?: throw $e;
                }
            }
        }
    }

    /**
     * Keeps pieces for an order: all lines or none.
     *
     * @param  array{string, int}  $ref
     * @param  array<int, int>  $lines  variant id => pieces
     *
     * @throws StockRefused
     */
    public function hold(array $ref, array $lines): void
    {
        // Always in the same order, so two orders cannot wait for each other.
        ksort($lines);

        DB::transaction(function () use ($ref, $lines): void {
            foreach ($lines as $variantId => $quantity) {
                $this->ask($variantId, fn () => Hold::query()->create([
                    'variant_id' => $variantId, 'quantity' => $quantity, 'ref_type' => $ref[0], 'ref_id' => $ref[1],
                ]));
            }
        });
    }

    /**
     * Gives the pieces back. Safe to call twice.
     *
     * @param  array{string, int}  $ref
     */
    public function release(array $ref): void
    {
        DB::transaction(fn () => $this->end($ref, 'released'));
    }

    /**
     * The parcel left: what was held is now sold. Safe to call twice.
     *
     * @param  array{string, int}  $ref
     */
    public function sell(array $ref): void
    {
        DB::transaction(function () use ($ref): void {
            foreach ($this->end($ref, 'used') as $hold) {
                $this->write($hold->variant_id, [
                    'kind' => Kind::Sold->value, 'change' => -$hold->quantity,
                    'ref_type' => $ref[0], 'ref_id' => $ref[1], 'hold_id' => $hold->id,
                ]);
            }
        });
    }

    /**
     * @param  array{string, int}  $ref
     * @return list<Hold> the holds this call has ended
     */
    private function end(array $ref, string $state): array
    {
        $holds = Hold::query()->where(['ref_type' => $ref[0], 'ref_id' => $ref[1], 'state' => 'held'])->orderBy('variant_id')->get();
        $ended = [];

        foreach ($holds as $hold) {
            // Somebody else may have ended it a moment ago; then nothing is changed here.
            if (Hold::query()->whereKey($hold->id)->where('state', 'held')->update(['state' => $state]) === 1) {
                $ended[] = $hold;
            }
        }

        return $ended;
    }

    /** @param array<string, mixed> $line */
    private function write(int $variantId, array $line): Move
    {
        $seat = request()->attributes->get('member');

        return $this->ask($variantId, fn () => Move::query()->create([
            'variant_id' => $variantId, 'by_name' => $seat instanceof Member ? $seat->name : null, ...$line,
        ])->refresh());
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    private function ask(int $variantId, Closure $work): mixed
    {
        try {
            // An inner step, so a "no" does not spoil the caller's transaction.
            return DB::transaction($work);
        } catch (QueryException $e) {
            throw match ($e->getCode()) {
                'PS001' => new StockRefused('short', $variantId),
                'PS002' => new StockRefused('changed', $variantId),
                'PS012' => new StockRefused('unused', $variantId),
                default => $e,
            };
        }
    }
}
