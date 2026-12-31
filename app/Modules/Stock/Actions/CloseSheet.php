<?php

namespace App\Modules\Stock\Actions;

use App\Modules\Stock\Enums\Kind;
use App\Modules\Stock\Models\Level;
use App\Modules\Stock\Models\Sheet;
use App\Modules\Stock\SheetRefused;
use App\Modules\Stock\SheetSums;
use App\Modules\Stock\StockBook;
use App\Modules\Stock\StockRefused;
use Illuminate\Support\Facades\DB;

/**
 * Puts the book right by what was found. Only the difference is written: pieces that left
 * or came while people were counting are in the book already and stay there.
 */
final class CloseSheet
{
    public function __construct(private readonly StockBook $stock) {}

    /**
     * @param  Kind  $why  what is said of pieces that are not there: lost, damaged or an earlier mistake
     * @param  string  $seen  the sign of the numbers on the page
     * @return int sizes with a difference
     *
     * @throws SheetRefused
     */
    public function __invoke(int $sheetId, Kind $why, string $seen): int
    {
        return DB::transaction(function () use ($sheetId, $why, $seen): int {
            $sheet = Sheet::query()->lockForUpdate()->findOrFail($sheetId);
            if ($sheet->state !== 'open') {
                throw new SheetRefused('ended');
            }
            $sums = SheetSums::of($sheet);
            if ($sums === []) {
                throw new SheetRefused('empty');
            }
            if (SheetSums::sign($sums) !== $seen) {
                throw new SheetRefused('moved');
            }

            // All of them in one order before anything is written, or an order of several sizes and this could wait for each other.
            DB::select('select lock_stock_levels(?)', ['{'.implode(',', array_keys($sums)).'}']);
            $gaps = array_filter(array_map(fn (array $sum) => $sum['found'] - $sum['book'], $sums));
            // Even an equal number is written down, as proof of the look. Those are most of a sheet, so they go together.
            $this->stock->looked(array_keys(array_diff_key($sums, $gaps)), ['sheet', $sheet->id]);
            foreach ($gaps as $id => $change) {
                $this->book($sheet, $id, $change, $why);
            }
            $sheet->update(['state' => 'closed']);

            return count($gaps);
        }, 3);
    }

    /** @throws SheetRefused */
    public function leave(int $sheetId): void
    {
        DB::transaction(function () use ($sheetId): void {
            $sheet = Sheet::query()->lockForUpdate()->findOrFail($sheetId);
            if ($sheet->state !== 'open') {
                throw new SheetRefused('ended');
            }
            $sheet->update(['state' => 'left']);
        }, 3);
    }

    private function book(Sheet $sheet, int $id, int $change, Kind $why): void
    {
        for ($try = 1; ; $try++) {
            $level = Level::query()->findOrFail($id);
            $kind = match (true) {
                $change < 0 => $why,
                ! $level->counted && $level->on_hand === 0 => Kind::Opening,
                default => Kind::Corrected,
            };
            try {
                $this->stock->move($id, $kind, $change, ref: ['sheet', $sheet->id], seen: $level->on_hand);

                return;
            } catch (StockRefused $e) {
                // A parcel left in this very moment: the difference is the same, only the number under it moved.
                if ($e->reason !== 'changed' || $try === 5) {
                    throw new SheetRefused(match ($e->reason) {
                        'short' => 'short',
                        'unused' => 'unused',
                        default => 'moved',
                    }, $id);
                }
            }
        }
    }
}
