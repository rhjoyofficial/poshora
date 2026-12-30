<?php

namespace App\Modules\Import;

use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\Variant;
use App\Modules\Import\Models\ImportRow;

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

        return $codes === [] ? [] : array_values(Variant::query()->where('active', true)->whereIn(Variant::query()->raw('lower(sku)'), $codes)->pluck('sku')->map(fn (string $code) => mb_strtolower($code))->all());
    }
}
