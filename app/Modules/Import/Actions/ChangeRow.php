<?php

namespace App\Modules\Import\Actions;

use App\Modules\Catalogue\Http\ProductForm;
use App\Modules\Import\Models\Import;
use App\Modules\Import\Models\ImportRow;
use App\Modules\Import\Questions;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * What the seller settles about one row.
 *
 * @phpstan-import-type About from ImportRow
 */
final class ChangeRow
{
    public function __construct(private readonly Questions $questions) {}

    /** @param array{name?: string, category?: string|null, skip?: bool, twin_ok?: bool, kinds?: list<array{price?: string|null, offer?: string|null, stock?: string|null}>} $typed */
    public function __invoke(Import $import, int $id, array $typed): void
    {
        DB::transaction(function () use ($import, $id, $typed): void {
            $row = ImportRow::query()->where('import_id', $import->id)->lockForUpdate()->findOrFail($id);
            if ($row->state === 'here') {
                throw ValidationException::withMessages(['row' => __('import.is_here')]);
            }

            isset($typed['name']) && $row->name = $typed['name'];
            array_key_exists('category', $typed) && $row->category = $typed['category'];
            isset($typed['skip']) && $row->skip = $typed['skip'];
            isset($typed['twin_ok']) && $row->twin_ok = $typed['twin_ok'];
            isset($typed['kinds']) && $row->about = $this->kinds($row->about, $typed['kinds']);

            $row->ask = $this->questions->of($row);
            // A second try after a fault begins with a change.
            [$row->state, $row->fault] = ['waiting', null];
            $row->save();
        });
    }

    /**
     * @param  About  $about
     * @param  list<array{price?: string|null, offer?: string|null, stock?: string|null}>  $typed
     * @return About
     */
    private function kinds(array $about, array $typed): array
    {
        if (count($typed) !== count($about['kinds'])) {
            throw ValidationException::withMessages(['row' => __('products.changed_elsewhere')]);
        }

        $wrong = [];
        foreach ($typed as $i => $kind) {
            $text = fn (string $key): ?string => ($kind[$key] ?? '') === '' ? null : (string) $kind[$key];
            $price = Money::read($text('price'));
            $offer = $text('offer') === null ? null : Money::read($text('offer'));
            $stock = $text('stock') === null ? null : ProductForm::pieces($text('stock'));

            if ($price === null || $price === 0) {
                $wrong["kinds.$i.price"] = __($price === 0 ? 'products.price_zero' : 'products.money_wrong');
            }
            if ($text('offer') !== null && ($offer === null || $offer === 0 || $offer >= $price)) {
                $wrong["kinds.$i.offer"] = __($offer === null ? 'products.money_wrong' : ($offer === 0 ? 'products.offer_zero' : 'products.offer_too_high'));
            }
            if ($text('stock') !== null && $stock === null) {
                $wrong["kinds.$i.stock"] = __('products.pieces_wrong');
            }
            $about['kinds'][$i] = ['price' => $price, 'offer' => $offer, 'stock' => $stock] + $about['kinds'][$i];
        }
        if ($wrong !== []) {
            throw ValidationException::withMessages($wrong);
        }
        // The seller has written taka now.
        $about['money'] = 'BDT';

        return $about;
    }
}
