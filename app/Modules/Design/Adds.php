<?php

namespace App\Modules\Design;

use App\Modules\Catalogue\Actions\SaveProduct;
use App\Modules\Catalogue\Claims;
use App\Modules\Catalogue\Http\ProductForm;
use App\Modules\Catalogue\Models\Category;
use App\Modules\Catalogue\PhotoStore;
use App\Modules\Design\Models\Add;
use App\Modules\Design\Models\Turn;
use App\Modules\Shops\Models\Member;
use App\Modules\Writing\Tidy;
use App\Support\Money;
use App\Support\Words;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * New products and categories from the chat. First a card with all that would be saved, then a
 * yes. A product begins as a draft, so buyers see it when the seller has looked at it.
 *
 * @phpstan-type Card array{kind: 'product'|'category', name: string, text?: string|null, category?: string|null, price?: int, offer_price?: int|null, pieces?: int|null}
 */
final class Adds
{
    /** More than this at once is a list, and a list comes in by a file. */
    public const MOST = 5;

    private const PIECES = 1_000_000;

    public function __construct(private readonly SaveProduct $save, private readonly PhotoStore $store) {}

    /**
     * @param  array<string, mixed>  $step  its text was made clean already
     * @param  list<Card>  $already  from earlier steps of the same wish
     * @return Card
     *
     * @throws DesignRefused
     */
    public function plan(array $step, Amounts $amounts, string $said, array $already): array
    {
        if (count($already) >= self::MOST) {
            throw new DesignRefused('many_adds');
        }
        $isProduct = $step['do'] === 'product_add';
        $name = $this->name($step['name'] ?? null, $isProduct ? 120 : 60, $said);
        if (! $isProduct) {
            $known = Category::named($name) !== null || in_array(mb_strtolower($name), array_map(fn (array $one) => $one['kind'] === 'category' ? mb_strtolower($one['name']) : null, $already), true);

            return $known ? throw new DesignRefused('same_already') : ['kind' => 'category', 'name' => $name];
        }

        $price = $amounts->take($step['amount'] ?? throw new DesignRefused('add_price'));
        $offer = isset($step['offer_amount']) ? $amounts->take($step['offer_amount']) : null;
        if ($price < 1 || ($offer !== null && $offer < 1)) {
            throw new DesignRefused('price_zero');
        }
        if ($offer !== null && $offer >= $price) {
            throw new DesignRefused('offer_over');
        }
        $pieces = isset($step['pieces']) ? $amounts->take($step['pieces']) : null;
        if ($pieces !== null && ($pieces % 100 !== 0 || $pieces > self::PIECES * 100)) {
            throw new DesignRefused('pieces');
        }
        $category = match (true) {
            is_int($step['category'] ?? null) => Category::query()->find($step['category'])->name ?? throw new DesignRefused('category'),
            isset($step['group']) => $this->name($step['group'], 60, $said),
            default => null,
        };

        return [
            'kind' => 'product', 'name' => $name, 'text' => is_string($step['text'] ?? null) && $step['text'] !== '' ? $step['text'] : null,
            'category' => $category, 'price' => $price, 'offer_price' => $offer, 'pieces' => $pieces === null ? null : intdiv($pieces, 100),
        ];
    }

    /**
     * Saves what stands on the card, all of it or nothing.
     *
     * @throws DesignRefused
     */
    public function accept(int $turn, Member $by): void
    {
        $spare = DB::transaction(function () use ($turn, $by): ?string {
            [$asked, $adds] = $this->open($turn);
            if ($adds->contains(fn (Add $one) => $one->isOld())) {
                throw new DesignRefused('offer_old');
            }
            foreach ($adds->sortBy(fn (Add $one) => [$one->kind === 'product', $one->id]) as $add) {
                $product = null;
                if ($add->kind === 'category') {
                    Category::namedOrNew($add->name);
                } else {
                    $product = $this->product($add, $asked, $by);
                }
                $add->update(['state' => 'done', 'product_id' => $product]);
            }

            return $this->spare($asked, $adds->contains('with_photo', true));
        });
        $spare === null || $this->store->drop($spare);
    }

    public function leave(int $turn): void
    {
        $spare = DB::transaction(function () use ($turn): ?string {
            return $this->left($this->open($turn)[0]);
        });
        $this->drop($spare);
    }

    /** Nothing comes of what still waits for a yes. Says which photo nobody needs now. */
    public function left(Turn $turn): ?string
    {
        $adds = Add::query()->where('turn_id', $turn->id)->where('state', 'open')->get();
        Add::query()->whereKey($adds->modelKeys())->update(['state' => 'left']);

        return $this->spare($turn, $adds->contains('with_photo', true));
    }

    /** After the end of the transaction: a file does not come back. */
    public function drop(?string $photo): void
    {
        $photo === null || $this->store->drop($photo);
    }

    /** @return array{Turn, Collection<int, Add>} */
    private function open(int $turn): array
    {
        $asked = Turn::query()->lockForUpdate()->findOrFail($turn);
        $adds = Add::query()->where('turn_id', $turn)->where('state', 'open')->orderBy('id')->get();

        return $adds->isEmpty() ? throw new DesignRefused('offer_gone') : [$asked, $adds];
    }

    /** The product has a picture of its own by now. The one that came with the wish goes, unless the design shows it. */
    private function spare(Turn $turn, bool $was): ?string
    {
        return $was && $turn->photo !== null && ! str_contains((string) json_encode($turn->draft), $turn->photo['path']) ? $turn->photo['path'] : null;
    }

    /** The same form as the product page sends, so the same checks stand in the way. */
    private function product(Add $add, Turn $turn, Member $by): int
    {
        $photo = $add->with_photo && $turn->photo !== null ? $this->picture($turn->photo['path']) : null;
        try {
            $form = ProductForm::create('/', 'POST', [
                'name' => $add->name, 'description' => $add->text, 'category' => $add->category, 'status' => 'draft',
                'variants' => [['price' => Money::plain((int) $add->price), 'offer_price' => $add->offer_price === null ? null : Money::plain($add->offer_price), 'stock' => $add->pieces === null ? null : (string) $add->pieces]],
                'photos' => $photo === null ? [] : ['new0'],
            ], [], ['files' => $photo === null ? [] : [$photo]]);
            $form->setContainer(app())->setRedirector(app('redirect'))->validateResolved();

            return ($this->save)($form, $by)->id;
        } finally {
            $photo === null || @unlink($photo->getPathname());
        }
    }

    private function picture(string $path): ?UploadedFile
    {
        $bytes = $this->store->bytes($path, PhotoStore::SIZES[0]);
        $name = $bytes === null ? false : tempnam(sys_get_temp_dir(), 'add');
        if ($name === false || file_put_contents($name, (string) $bytes) === false) {
            return null;
        }

        return new UploadedFile($name, 'photo', test: true);
    }

    private function name(mixed $name, int $most, string $said): string
    {
        $clean = is_string($name) ? Tidy::text($name, $most, $said) : '';
        if (mb_strlen($clean) < 2) {
            throw new DesignRefused('add_name');
        }

        return Claims::in($clean) === [] ? Words::cut($clean, $most) : throw new DesignRefused('unproved');
    }
}
