<?php

namespace App\Modules\Catalogue\Http;

use App\Modules\Catalogue\Claims;
use App\Modules\Catalogue\Models\Variant;
use App\Modules\Couriers\Weight;
use App\Modules\Orders\Models\Tag;
use App\Modules\Orders\TagNames;
use App\Support\Money;
use App\Support\Phone;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Validator;

/** What the product page sends, checked and turned into plain numbers. */
final class ProductForm extends FormRequest
{
    public const MOST_PHOTOS = 8;

    public const MOST_VARIANTS = 100;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'description' => ['nullable', 'string', 'max:5000'],
            'category' => ['nullable', 'string', 'max:60'],
            'status' => ['required', 'in:draft,live'],
            'option1_name' => ['nullable', 'string', 'max:30', 'required_with:option2_name'],
            'option2_name' => ['nullable', 'string', 'max:30'],
            'sell_without_stock' => ['boolean'],
            'version' => ['nullable', 'integer'],
            // The words for which the seller ticked "I have papers", as they were shown.
            'papers' => ['array', 'list', 'max:500'],
            'papers.*' => ['string', 'max:100'],
            'variants' => ['required', 'array', 'list', 'min:1', 'max:'.($this->filled('option1_name') ? self::MOST_VARIANTS : 1)],
            'variants.*' => ['array'],
            'variants.*.id' => ['nullable', 'integer', 'min:1', 'max:999999999999999999', 'distinct'],
            'variants.*.option1' => ['nullable', 'string', 'max:40'],
            'variants.*.option2' => ['nullable', 'string', 'max:40'],
            'variants.*.sku' => ['nullable', 'string', 'max:40'],
            'variants.*.price' => ['required', 'string', 'max:20'],
            'variants.*.offer_price' => ['nullable', 'string', 'max:20'],
            'variants.*.cost' => ['nullable', 'string', 'max:20'],
            'variants.*.cost_was' => ['nullable', 'integer'],
            'variants.*.stock' => ['nullable', 'string', 'max:12'],
            'variants.*.grams' => ['nullable', 'integer', 'min:1', 'max:'.Weight::MOST],
            'tags' => ['array', 'list', 'max:'.TagNames::MOST],
            'tags.*' => ['string', 'max:'.Tag::LONGEST],
            'photos' => ['array', 'list', 'max:'.self::MOST_PHOTOS],
            // An id of a photo that is there, or "new0" for the first new file.
            'photos.*' => ['string', 'regex:/^(?:[1-9][0-9]{0,17}|new(?:0|[1-9][0-9]?))$/D', 'distinct'],
            'files' => ['array', 'list', 'max:'.self::MOST_PHOTOS],
            'files.*' => ['file', 'max:12288'],
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $check): void {
            if ($check->errors()->isNotEmpty()) {
                return;
            }

            $seen = [];
            $codes = [];

            foreach ($this->rows() as $i => $row) {
                foreach (['price', 'offer_price', 'cost'] as $field) {
                    if ($row[$field] !== null && Money::read($row[$field]) === null) {
                        $check->errors()->add("variants.$i.$field", __('products.money_wrong'));
                    }
                }

                foreach (['price', 'offer_price'] as $field) {
                    if ($row[$field] !== null && Money::read($row[$field]) === 0) {
                        $check->errors()->add("variants.$i.$field", __($field === 'price' ? 'products.price_zero' : 'products.offer_zero'));
                    }
                }

                if ($row['id'] !== null && $row['cost'] === null && $row['cost_was'] !== null) {
                    $check->errors()->add("variants.$i.cost", __('products.cost_stays'));
                }

                if ($row['offer_price'] !== null && Money::read($row['offer_price']) >= Money::read($row['price'])) {
                    $check->errors()->add("variants.$i.offer_price", __('products.offer_too_high'));
                }

                if ($row['stock'] !== null && self::pieces($row['stock']) === null) {
                    $check->errors()->add("variants.$i.stock", __('products.pieces_wrong'));
                }

                if ($this->filled('option1_name') && $row['option1'] === null) {
                    $check->errors()->add("variants.$i.option1", __('products.option_missing'));
                }

                if ($this->filled('option2_name') && $row['option2'] === null) {
                    $check->errors()->add("variants.$i.option2", __('products.option_missing'));
                }

                $name = Str::lower("{$row['option1']}\n{$row['option2']}");
                $code = Str::lower($row['sku'] ?? '');

                if (in_array($name, $seen, true)) {
                    $check->errors()->add("variants.$i.option1", __('products.option_twice'));
                }

                if ($code !== '' && in_array($code, $codes, true)) {
                    $check->errors()->add("variants.$i.sku", __('products.code_twice'));
                }

                $seen[] = $name;
                $codes[] = $code;
            }

            $this->notUnderOtherBars($check);
        }];
    }

    /** A scan of this code would find the other size. */
    private function notUnderOtherBars(Validator $check): void
    {
        $rows = $this->rows();
        $own = Variant::query()->whereKey(array_filter(array_map(fn (array $row) => (int) $row['id'], $rows)))->get(['id', 'product_id', 'sku'])->keyBy('id');
        // One that stood here before stays: it must not hold up a new price.
        $codes = array_filter(array_map(fn (array $row) => Str::upper($row['sku'] ?? ''), $rows), fn (string $code, int $i) => $code !== '' && $code !== Str::upper((string) $own->get((int) $rows[$i]['id'])?->sku), ARRAY_FILTER_USE_BOTH);
        $bars = $codes === [] ? [] : Variant::query()->where('active', true)->whereHas('product', fn ($product) => $product->whereNull('binned_at'))

            // A size that is left out of this form goes, and its bars with it.
            ->where(fn ($one) => $one->whereNotIn('product_id', $own->pluck('product_id'))->orWhereIn('id', $own->keys()))
            ->whereIn(DB::raw('upper(barcode)'), array_values($codes))->get(['id', 'barcode'])->mapWithKeys(fn (Variant $one) => [Str::upper((string) $one->barcode) => $one->id])->all();
        foreach ($codes as $i => $code) {
            if (isset($bars[$code]) && $bars[$code] !== (int) $rows[$i]['id']) {
                $check->errors()->add("variants.$i.sku", __('products.code_taken'));
            }
        }
    }

    /** @return array{name: string, description: string|null, category: string|null, status: string, option1_name: string|null, option2_name: string|null} */
    public function about(): array
    {
        $text = fn (string $key): ?string => $this->filled($key) ? (string) $this->string($key) : null;

        return [
            'name' => (string) $this->string('name'), 'description' => $text('description'), 'category' => $text('category'),
            'status' => (string) $this->string('status'), 'option1_name' => $text('option1_name'), 'option2_name' => $text('option2_name'),
        ];
    }

    /** @return list<string> */
    public function tags(): array
    {
        return array_values(array_filter((array) $this->input('tags', []), is_string(...)));
    }

    /** @return array<string, list<string>> what the texts claim, by sentence */
    public function claims(): array
    {
        $about = $this->about();
        $kinds = array_unique(array_merge(...array_map(fn (array $row) => [$row['option1'], $row['option2']], $this->variants())));

        return Claims::in($about['name'], $about['description'], $about['category'], $about['option1_name'], $about['option2_name'], ...array_values($kinds));
    }

    /** @return list<array{id: int|null, option1: string, option2: string, sku: string|null, price: int, offer_price: int|null, cost: int|null, cost_was: int|null, stock: int|null, grams: int|null}> */
    public function variants(): array
    {
        return array_map(fn (array $row): array => [
            'id' => $row['id'] === null ? null : (int) $row['id'],
            'option1' => $this->filled('option1_name') ? (string) $row['option1'] : '',
            'option2' => $this->filled('option2_name') ? (string) $row['option2'] : '',
            'sku' => $row['sku'],
            'price' => (int) Money::read($row['price']),
            'offer_price' => $row['offer_price'] === null ? null : Money::read($row['offer_price']),
            'cost' => $row['cost'] === null ? null : Money::read($row['cost']),
            'cost_was' => $row['cost_was'] === null ? null : (int) $row['cost_was'],
            'stock' => $row['stock'] === null ? null : self::pieces($row['stock']),
            'grams' => $row['grams'] === null ? null : (int) $row['grams'],
        ], $this->rows());
    }

    /** @return list<int|UploadedFile> photos in the order they should stand */
    public function photoOrder(): array
    {
        $files = array_values(array_filter((array) $this->file('files', []), fn ($file) => $file instanceof UploadedFile));
        $order = [];

        foreach ((array) $this->input('photos', []) as $item) {
            $item = (string) $item;
            $order[] = str_starts_with($item, 'new') ? ($files[(int) substr($item, 3)] ?? null) : (int) $item;
        }

        return array_values(array_filter($order, fn ($item) => $item !== null));
    }

    public static function pieces(string $typed): ?int
    {
        $text = str_replace([',', ' '], '', Phone::latinDigits($typed));

        return preg_match('/^\d{1,7}$/D', $text) === 1 && (int) $text <= 1_000_000 ? (int) $text : null;
    }

    /** @return list<array{id: string|null, option1: string|null, option2: string|null, sku: string|null, price: string|null, offer_price: string|null, cost: string|null, cost_was: string|null, stock: string|null, grams: string|null}> */
    private function rows(): array
    {
        $rows = [];

        foreach ((array) $this->input('variants', []) as $row) {
            $row = (array) $row;
            $text = fn (string $key): ?string => isset($row[$key]) && is_scalar($row[$key]) && (string) $row[$key] !== '' ? (string) $row[$key] : null;
            $rows[] = [
                'id' => $text('id'), 'option1' => $text('option1'), 'option2' => $text('option2'), 'sku' => $text('sku'), 'price' => $text('price'),
                'offer_price' => $text('offer_price'), 'cost' => $text('cost'), 'cost_was' => $text('cost_was'), 'stock' => $text('stock'), 'grams' => $text('grams'),
            ];
        }

        return $rows;
    }
}
