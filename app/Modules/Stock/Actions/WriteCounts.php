<?php

namespace App\Modules\Stock\Actions;

use App\Modules\Orders\Actions\History;
use App\Modules\Stock\Models\Level;
use App\Modules\Stock\Models\Sheet;
use App\Modules\Stock\Models\SheetCount;
use App\Modules\Stock\SheetRefused;
use App\Support\Tenancy\Tenant;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/** Writes numbers on an open sheet. A number replaces the earlier one of the same hand, so nothing is added twice. */
final class WriteCounts
{
    /** More than this belongs on a second sheet, by category. */
    public const MOST = 5000;

    public function __construct(private readonly Tenant $tenant) {}

    /**
     * @param  array<int, int>  $found  variant id => pieces this hand has found so far
     * @param  array<int, string>  $typed  variant id => sign of the number that was typed, not scanned piece by piece: the person looked at the shelf of now
     * @return array<int, int> variant id => pieces: a typed number that cannot stand, because others counted this size too. This is what the hand had before
     *
     * @throws SheetRefused
     */
    public function __invoke(Sheet $sheet, string $hand, array $found, array $typed = []): array
    {
        $typed = array_intersect_key($typed, $found);

        return $this->write(function () use ($sheet, $hand, $found, $typed): array {
            $this->alone($sheet, array_keys($typed));
            $left = $this->begin($sheet, $hand, $found, $typed);
            $this->put($sheet, $hand, array_diff_key($found, $left), $typed);

            return $left;
        });
    }

    /**
     * A person looked again: this number stands for all hands together, and belongs to the book of now. The phones do not
     * hear of it and send their own numbers on, so what they had is kept and taken off from those.
     *
     * @param  int|null  $pieces  null takes the size off the sheet
     *
     * @throws SheetRefused
     */
    public function instead(Sheet $sheet, string $hand, int $variantId, ?int $pieces): void
    {
        $this->write(function () use ($sheet, $hand, $variantId, $pieces): void {
            $this->alone($sheet, [$variantId]);
            $rows = SheetCount::query()->where('sheet_id', $sheet->id)->where('variant_id', $variantId);
            $rows->clone()->where('whole', true)->delete();
            $rows->clone()->update(['before' => DB::raw('pieces'), 'off' => $pieces === null]);
            $pieces === null ?: $this->put($sheet, $hand, [$variantId => $pieces], whole: true);
        });
    }

    /** @throws SheetRefused every size of the sheet that nobody has counted is not there */
    public function nothingElse(Sheet $sheet, string $hand): void
    {
        $this->write(function () use ($sheet, $hand): void {
            $missing = $sheet->sizes()->whereNotIn('id', SheetCount::query()->where('sheet_id', $sheet->id)->where('off', false)->select('variant_id'))->orderBy('id')->limit(self::MOST + 1)->pluck('id')->all();
            $this->put($sheet, $hand, array_fill_keys(array_map(intval(...), $missing), 0));
        });
    }

    /**
     * A typed number of a hand that counts a size alone begins again, with the book of now. It takes the place of a number
     * from "Look it over" only if it can be all that lies there. A smaller one may be one pile of several.
     *
     * @param  array<int, int>  $found
     * @param  array<int, string>  $typed
     * @return array<int, int>
     */
    private function begin(Sheet $sheet, string $hand, array $found, array $typed): array
    {
        if ($typed === []) {
            return [];
        }
        $left = [];
        $all = SheetCount::query()->where('sheet_id', $sheet->id)->whereIn('variant_id', array_keys($typed))->get()->groupBy('variant_id');
        $now = Level::query()->whereKey(array_keys($typed))->pluck('on_hand', 'variant_id');
        foreach ($typed as $id => $sign) {
            $rows = $all->get($id) ?? new Collection;
            $mine = $rows->firstWhere('hand', $hand);
            if ($mine !== null && $mine->typed === $sign) {
                // A message that came twice, or pieces scanned after the number was typed.
                continue;
            }
            $here = $rows->filter(fn (SheetCount $row) => ! $row->off);
            $whole = $here->firstWhere('whole', true);
            if ($whole !== null) {
                $thought = max(0, (int) $here->sum(fn (SheetCount $row) => $row->pieces - $row->before)) - $whole->book + (int) $now->get($id);
                if ($mine === null || $here->contains(fn (SheetCount $row) => $row->hand !== $hand && ! $row->whole) || $found[$id] < $thought) {
                    $left[$id] = $mine->pieces ?? 0;
                } else {
                    $mine->delete();
                    $whole->delete();
                }

                continue;
            }
            $others = $here->contains(fn (SheetCount $row) => $row->hand !== $hand && $row->pieces > $row->before);
            if ($others && $mine !== null && ! $mine->off) {
                if ($mine->before > 0 || $mine->book !== $now->get($id)) {
                    // Whose pieces left meanwhile, nobody knows.
                    $left[$id] = $mine->pieces;
                }

                continue;
            }
            $mine?->delete();
        }

        return $left;
    }

    /**
     * One after the other for the same size. Always in the same order, so two people cannot wait for each other.
     *
     * @param  list<int>  $ids
     */
    private function alone(Sheet $sheet, array $ids): void
    {
        sort($ids);
        foreach ($ids as $id) {
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 13))', ["$sheet->id $id"]);
        }
    }

    /**
     * @param  array<int, int>  $found
     * @param  array<int, string>  $typed
     */
    private function put(Sheet $sheet, string $hand, array $found, array $typed = [], bool $whole = false): void
    {
        ksort($found);
        foreach (array_chunk($found, 500, true) as $some) {
            SheetCount::query()->toBase()->upsert(array_map(fn (int $id, int $pieces) => [
                'shop_id' => $this->tenant->requireShopId(), 'sheet_id' => $sheet->id, 'variant_id' => $id, 'hand' => $hand, 'pieces' => $pieces, 'whole' => $whole, 'typed' => $typed[$id] ?? null, 'by_name' => History::person(),
            ], array_keys($some), $some), ['sheet_id', 'variant_id', 'hand'], ['pieces', 'typed' => DB::raw('coalesce(excluded.typed, stock_sheet_counts.typed)')]);
        }
        if (SheetCount::query()->where('sheet_id', $sheet->id)->distinct()->count('variant_id') > self::MOST) {
            throw new SheetRefused('many');
        }
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    private function write(Closure $work): mixed
    {
        try {
            return DB::transaction($work, 3);
        } catch (QueryException $e) {
            throw $e->getCode() === 'PS006' ? new SheetRefused('ended') : $e;
        }
    }
}
