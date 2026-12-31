<?php

namespace App\Modules\Stock;

use App\Modules\Stock\Models\Sheet;
use App\Modules\Stock\Models\SheetCount;
use stdClass;

/**
 * What all hands together found, against what the book said when the first of those who found something began, or when
 * somebody last counted the size anew. If nobody found anything, it is the book of the last one who looked. By time and not by number: a hand can begin again.
 */
final class SheetSums
{
    /** @return array<int, array{found: int, book: int}> variant id => pieces */
    public static function of(Sheet $sheet): array
    {
        return SheetCount::query()->toBase()->where('sheet_id', $sheet->id)->where('off', false)->groupBy('variant_id')->orderBy('variant_id')
            ->selectRaw('variant_id, greatest(0, sum(pieces - before)) as found, coalesce((array_agg(book order by created_at desc, id desc) filter (where whole))[1], (array_agg(book order by created_at, id) filter (where pieces > before))[1], (array_agg(book order by created_at desc, id desc))[1]) as book')->get()
            ->mapWithKeys(fn (stdClass $row) => [(int) $row->variant_id => ['found' => (int) $row->found, 'book' => (int) $row->book]])->all();
    }

    /**
     * A sign of the numbers a person has seen. When it is another one, somebody went on counting.
     *
     * @param  array<int, array{found: int, book: int}>  $sums
     */
    public static function sign(array $sums): string
    {
        return substr(hash('sha256', (string) json_encode($sums)), 0, 24);
    }
}
