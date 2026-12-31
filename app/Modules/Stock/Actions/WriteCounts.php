<?php

namespace App\Modules\Stock\Actions;

use App\Modules\Orders\Actions\History;
use App\Modules\Stock\Models\Sheet;
use App\Modules\Stock\Models\SheetCount;
use App\Modules\Stock\SheetRefused;
use App\Support\Tenancy\Tenant;
use Closure;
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
     * @param  list<int>  $anew  sizes whose number was typed, not scanned piece by piece: the person looked at the shelf of now
     *
     * @throws SheetRefused
     */
    public function __invoke(Sheet $sheet, string $hand, array $found, array $anew = []): void
    {
        $this->write(function () use ($sheet, $hand, $found, $anew): void {
            $this->forget($sheet, $hand, array_intersect_key($found, array_flip($anew)));
            $this->put($sheet, $hand, $found);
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
            SheetCount::query()->where('sheet_id', $sheet->id)->where('variant_id', $variantId)->update(['before' => DB::raw('pieces'), 'off' => $pieces === null]);
            $pieces === null ?: $this->put($sheet, $hand, [$variantId => $pieces], true);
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
     * A typed number that nobody else has added to begins again, with the book of now.
     *
     * @param  array<int, int>  $typed
     */
    private function forget(Sheet $sheet, string $hand, array $typed): void
    {
        foreach ($typed as $id => $pieces) {
            $rows = SheetCount::query()->where('sheet_id', $sheet->id)->where('variant_id', $id)->get();
            $mine = $rows->firstWhere('hand', $hand);
            // The same number once more is a message that came twice.
            if ($mine !== null && $mine->pieces !== $pieces && $rows->where('hand', '<>', $hand)->where('off', false)->isEmpty()) {
                $mine->delete();
            }
        }
    }

    /** @param array<int, int> $found */
    private function put(Sheet $sheet, string $hand, array $found, bool $whole = false): void
    {
        ksort($found);
        foreach (array_chunk($found, 500, true) as $some) {
            SheetCount::query()->toBase()->upsert(array_map(fn (int $id, int $pieces) => [
                'shop_id' => $this->tenant->requireShopId(), 'sheet_id' => $sheet->id, 'variant_id' => $id, 'hand' => $hand, 'pieces' => $pieces, 'whole' => $whole, 'by_name' => History::person(),
            ], array_keys($some), $some), ['sheet_id', 'variant_id', 'hand'], ['pieces']);
        }
        if (SheetCount::query()->where('sheet_id', $sheet->id)->distinct()->count('variant_id') > self::MOST) {
            throw new SheetRefused('many');
        }
    }

    /** @param Closure(): mixed $work */
    private function write(Closure $work): void
    {
        try {
            DB::transaction($work);
        } catch (QueryException $e) {
            throw $e->getCode() === 'PS006' ? new SheetRefused('ended') : $e;
        }
    }
}
