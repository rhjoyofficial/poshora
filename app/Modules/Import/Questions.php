<?php

namespace App\Modules\Import;

use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\Variant;
use App\Modules\Import\Models\ImportRow;
use Illuminate\Support\Facades\DB;

/** What a person must settle about a row before it can become a product. */
final class Questions
{
    /** @return 'name'|'price'|'twice'|null */
    public function of(ImportRow $row): ?string
    {
        $about = $row->about;

        return match (true) {
            mb_strlen($row->name) < 2 => 'name',
            // Another currency is never counted over by us.
            array_filter($about['kinds'], fn (array $kind) => $kind['price'] === null) !== [] || $about['kinds'] === [] => 'price',
            ! in_array($about['money'], [null, 'BDT'], true) => 'price',
            ! $row->twin_ok && $this->isHere($row) => 'twice',
            default => null,
        };
    }

    private function isHere(ImportRow $row): bool
    {
        if (Product::query()->whereRaw('lower(name) = lower(?)', [$row->name])->exists() || $this->takenCodes($row) !== []) {
            return true;
        }

        return ImportRow::query()->where('import_id', $row->import_id)->where('skip', false)->where('state', '<>', 'here')->whereRaw('lower(name) = lower(?)', [$row->name])
            ->when($row->exists, fn ($query) => $query->where('id', '<', $row->id))->exists();
    }

    /** @return list<string> the codes of this row that a product here has already, in small letters */
    public function takenCodes(ImportRow $row): array
    {
        $codes = array_values(array_unique(array_filter(array_map(fn (array $kind) => mb_strtolower($kind['code'] ?? ''), $row->about['kinds']))));

        if ($codes === []) {
            return [];
        }
        // Also what stands under the bars of a size: a scan would find that one.
        $found = Variant::query()->where('active', true)->where(fn ($either) => $either->whereIn(DB::raw('lower(sku)'), $codes)->orWhereIn(DB::raw('lower(barcode)'), $codes))->get(['id', 'sku', 'barcode']);

        return array_values(array_intersect($codes, $found->flatMap(fn (Variant $one) => [mb_strtolower((string) $one->sku), mb_strtolower((string) $one->barcode)])->all()));
    }
}
