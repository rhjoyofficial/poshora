<?php

namespace App\Modules\Catalogue\Actions;

use App\Modules\Catalogue\Claims;
use App\Modules\Catalogue\Http\ProductForm;
use App\Modules\Catalogue\Models\Category;
use App\Modules\Catalogue\Models\Photo;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\Variant;
use App\Modules\Catalogue\PhotoStore;
use App\Modules\Orders\TagNames;
use App\Modules\Shops\Enums\Permission;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Member;
use App\Modules\Stock\Enums\Kind;
use App\Modules\Stock\StockBook;
use App\Support\Audit\AuditLog;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

final class SaveProduct
{
    public function __construct(
        private readonly StockBook $book,
        private readonly PhotoStore $store,
        private readonly AuditLog $audit,
    ) {}

    public function __invoke(ProductForm $form, Member $by, ?int $id = null): Product
    {
        // Files first: writing them is slow, and nobody should wait on a lock for it.
        $photos = $this->writeNewPhotos($form->photoOrder());

        try {
            [$product, $gone] = DB::transaction(function () use ($form, $by, $id, $photos): array {
                $tags = TagNames::ids('product', $form->tags(), 'tags');
                $product = $this->about($form, $id);
                $product->tags()->sync($tags);
                $this->variants($product, $form, $by);
                $gone = $this->photos($product, $photos);
                // Two sizes with one name, or a code used twice, show up now.
                DB::statement('set constraints all immediate');
                DB::statement('set constraints all deferred');

                return [$product, $gone];
            });
        } catch (Throwable $e) {
            foreach ($photos as $photo) {
                is_array($photo) && $this->store->drop($photo['path']);
            }

            throw $this->explain($e, $form);
        }

        foreach ($gone as $path) {
            $this->store->drop($path);
        }

        return $product;
    }

    private function about(ProductForm $form, ?int $id): Product
    {
        $about = $form->about();
        // The lock makes two people saving the same product go one after the other.
        $product = $id === null ? new Product : Product::query()->lockForUpdate()->findOrFail($id);
        $before = $product->exists ? $product->status : null;

        // The form holds the whole product. From an older page it would take away
        // what somebody else has added since.
        if ($product->exists && $form->integer('version') !== $product->version) {
            throw ValidationException::withMessages(['version' => __('products.changed_by_other')]);
        }
        $product->version = $product->exists ? $product->version + 1 : 1;
        $proved = $this->papers($product, $form);

        $product->fill([
            'name' => $about['name'], 'description' => $about['description'], 'status' => $about['status'],
            'option1_name' => $about['option1_name'], 'option2_name' => $about['option2_name'],
            'category_id' => $about['category'] === null ? null : $this->category($about['category']),
        ])->save();

        if ($before !== $product->status) {
            $this->audit->write($before === null ? 'product.added' : 'product.status_changed', $product,
                $before === null ? null : ['status' => $before], ['name' => $product->name, 'status' => $product->status]);
        }
        if ($proved !== []) {
            $this->audit->write('product.papers', $product, null, ['name' => $product->name, 'words' => $proved]);
        }

        return $product;
    }

    /**
     * A draft may say anything. In the shop stands only what the seller says to have papers for.
     *
     * @return list<string> the words that were proved just now
     */
    private function papers(Product $product, ProductForm $form): array
    {
        $claims = $form->claims();
        $before = $product->exists ? $product->papers : [];
        $shown = array_filter((array) $form->input('papers', []), is_string(...));
        // Only the words that stood on the page when the box was ticked.
        $now = array_filter(array_diff_key($claims, array_flip($before)), fn (array $words) => array_diff($words, $shown) === []);
        // More than this is never proved, so the rest stays open and the product stays a draft.
        $product->papers = array_slice(array_values(array_unique([...array_intersect($before, array_keys($claims)), ...array_keys($now)])), 0, 200);

        $open = Claims::flat(array_diff_key($claims, array_flip($product->papers)));
        if ($open !== [] && $form->about()['status'] === 'live') {
            throw ValidationException::withMessages(array_combine(array_map(fn (int $i) => "claims.$i", array_keys($open)), $open));
        }

        return Claims::all($now);
    }

    private function category(string $name): int
    {
        if (($found = $this->findCategory($name)) !== null) {
            return $found;
        }

        try {
            return DB::transaction(fn () => Category::query()->create(['name' => $name])->id);
        } catch (QueryException $e) {
            // Somebody added the same name at this very moment.
            return $this->findCategory($name) ?? throw $e;
        }
    }

    /** @phpstan-impure */
    private function findCategory(string $name): ?int
    {
        return Category::query()->whereRaw('lower(name) = lower(?)', [$name])->first()?->id;
    }

    private function variants(Product $product, ProductForm $form, Member $by): void
    {
        $old = Variant::query()->with('level')->where('product_id', $product->id)->where('active', true)->get()->keyBy('id');
        $rows = $form->variants();
        $first = $old->isEmpty();
        $free = $old->contains('sell_without_stock', true);
        $freeNow = $by->role === Role::Owner ? $form->boolean('sell_without_stock') : $free;
        /** @var array<int, Closure(): void> $stock what touches the stock, by variant */
        $stock = [];

        foreach ($old->except(array_filter(array_column($rows, 'id'))) as $variant) {
            $stock[$variant->id] = function () use ($product, $variant): void {
                $this->retire($variant);
                $this->audit->write('product.kind_removed', $variant, ['name' => $this->named($product, $variant)]);
            };
        }

        foreach ($rows as $i => $row) {
            $variant = $row['id'] === null ? new Variant(['product_id' => $product->id]) : $old->get($row['id']);

            if ($variant === null) {
                throw ValidationException::withMessages(["variants.$i.price" => __('products.changed_elsewhere')]);
            }

            $before = $variant->exists ? $variant->only('price', 'offer_price') : null;
            $variant->sell_without_stock = $freeNow;
            $variant->fill([
                'option1' => $row['option1'], 'option2' => $row['option2'], 'sku' => $row['sku'],
                'price' => $row['price'], 'offer_price' => $row['offer_price'], 'grams' => $row['grams'], 'position' => $i,
            ]);

            $variant->save();
            $after = $variant->only('price', 'offer_price');

            if ($before !== null && $before !== $after) {
                $this->audit->write('product.price_changed', $variant, $before, [...$after, 'name' => $this->named($product, $variant)]);
            }
            if ($before === null && ! $first) {
                $this->audit->write('product.kind_added', $variant, null, [...$after, 'name' => $this->named($product, $variant)]);
            }

            $stock[$variant->id] = fn () => $this->stock($variant, $row, $before === null, $by->may(Permission::Costs));
        }

        // In the same order as an order takes them, so the two never wait for each other.
        ksort($stock);
        foreach ($stock as $step) {
            $step();
        }

        if ($free !== $freeNow) {
            $this->audit->write('product.free_sell_changed', $product, ['on' => $free], ['on' => $freeNow, 'name' => $product->name]);
        }
    }

    private function named(Product $product, Variant $variant): string
    {
        return trim("$product->name {$variant->label()}");
    }

    /** @param array{cost: int|null, cost_was: int|null, stock: int|null} $row */
    private function stock(Variant $variant, array $row, bool $new, bool $mayCost): void
    {
        $cost = $mayCost ? $row['cost'] : null;

        if ($new && $row['stock'] !== null) {
            $this->book->move($variant->id, Kind::Opening, $row['stock'], $cost);

            return;
        }

        // Only if the person changed it on the page. The average may have moved by
        // itself since then, and an old number must not come back.
        if ($cost !== null && ($new || $cost !== $row['cost_was'])) {
            $this->book->move($variant->id, Kind::Cost, 0, $cost);
        }
    }

    private function retire(Variant $variant): void
    {
        try {
            DB::transaction(fn () => $variant->update(['active' => false]));
        } catch (QueryException $e) {
            throw $e->getCode() === 'PS004'
                ? ValidationException::withMessages(['variants' => __('products.still_stock', ['name' => $variant->label()])])
                : $e;
        }
    }

    /**
     * @param  list<int|UploadedFile>  $order
     * @return list<int|array{path: string, width: int, height: int}>
     */
    private function writeNewPhotos(array $order): array
    {
        $done = [];

        foreach ($order as $item) {
            $photo = $item instanceof UploadedFile ? $this->store->put($item) : $item;

            if ($photo === null) {
                foreach ($done as $earlier) {
                    is_array($earlier) && $this->store->drop($earlier['path']);
                }

                throw ValidationException::withMessages(['files' => __('products.photo_wrong')]);
            }

            $done[] = $photo;
        }

        return $done;
    }

    /**
     * @param  list<int|array{path: string, width: int, height: int}>  $photos
     * @return list<string> files that no longer belong to anything
     */
    private function photos(Product $product, array $photos): array
    {
        $old = Photo::query()->where('product_id', $product->id)->get()->keyBy('id');
        $gone = $old->except(array_filter($photos, is_int(...)));
        Photo::query()->whereKey($gone->modelKeys())->delete();

        foreach ($photos as $position => $photo) {
            if (is_array($photo)) {
                Photo::query()->create([...$photo, 'product_id' => $product->id, 'position' => $position]);
            } else {
                $old->get($photo)?->update(['position' => $position]);
            }
        }

        return array_values($gone->pluck('path')->all());
    }

    private function explain(Throwable $e, ProductForm $form): Throwable
    {
        if (! $e instanceof QueryException || $e->getCode() !== '23P01') {
            return $e;
        }

        if (! str_contains($e->getMessage(), 'variants_code_once')) {
            return ValidationException::withMessages(['variants' => __('products.option_twice')]);
        }

        $wrong = [];
        foreach ($form->variants() as $i => $row) {
            $taken = $row['sku'] === null ? null : Variant::query()->whereRaw('lower(sku) = lower(?)', [$row['sku']])
                ->where('active', true)->when($row['id'], fn ($query, int $id) => $query->whereKeyNot($id))->with('product')->first();
            if ($taken instanceof Variant) {
                $wrong["variants.$i.sku"] = __($taken->product->binned_at === null ? 'products.code_taken' : 'products.code_in_bin');
            }
        }

        return ValidationException::withMessages($wrong ?: ['variants' => __('products.code_taken')]);
    }
}
