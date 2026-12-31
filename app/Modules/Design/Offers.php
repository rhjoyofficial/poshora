<?php

namespace App\Modules\Design;

use App\Modules\Catalogue\Actions\ChangeSale;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\Variant;
use App\Modules\Design\Models\Offer;
use App\Modules\Design\Models\Turn;
use App\Modules\Stock\Enums\Kind;
use App\Modules\Stock\StockBook;
use App\Modules\Stock\StockRefused;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/** Prices and stock that were asked for in the chat: worked out here, shown with before and after, done after a yes. */
final class Offers
{
    /** More lines than this nobody reads before saying yes. */
    public const MOST = 60;

    private const PIECES = 1_000_000;

    public function __construct(private readonly StockBook $stock, private readonly ChangeSale $sale) {}

    /**
     * What a step would change, on top of what the steps before it said. Lines that end where
     * they began stay in here, because they can take back what an earlier step wanted.
     *
     * @param  array<string, mixed>  $step
     * @param  array<string, array{kind: string, product_id: int, variant_id: int|null, before: int|null, after: int|null}>  $already  from earlier steps of the same wish
     * @return array<string, array{kind: string, product_id: int, variant_id: int|null, before: int|null, after: int|null}>
     *
     * @throws DesignRefused
     */
    public function plan(array $step, Amounts $said, array $already = []): array
    {
        $field = $step['field'] ?? null;
        $how = $step['how'] ?? null;
        $lines = [];

        foreach ($this->products($step) as $product) {
            if ($field === 'show') {
                $after = match ($how) {
                    'on' => 1, 'off' => 0, default => throw new DesignRefused('step')
                };
                $lines["show:$product->id"] = ['kind' => 'show', 'product_id' => $product->id, 'variant_id' => null, 'before' => $product->status === 'live' ? 1 : 0, 'after' => $after];

                continue;
            }
            foreach ($this->sizes($product, $step['size'] ?? null) as $size) {
                $price = $already["price:$size->id"]['after'] ?? $size->price;
                [$before, $after] = match ($field) {
                    'price' => [$size->price, $this->money($price, $how, $step['amount'] ?? null, $said)],
                    // "20 less" on an offer is said of the price, not of the offer before.
                    'offer' => [$size->offer_price, $how === 'off' ? null : $this->money($price, $how, $step['amount'] ?? null, $said)],
                    'stock' => [$size->level->on_hand, $this->pieces($size->level->on_hand, $how, $step['amount'] ?? null, $said)],
                    default => throw new DesignRefused('step'),
                };
                $lines["$field:$size->id"] = ['kind' => $field, 'product_id' => $product->id, 'variant_id' => $size->id, 'before' => $before, 'after' => $after];
            }
        }

        $new = array_filter($lines, fn (array $line, string $key) => $line['after'] !== ($already[$key] ?? ['after' => $line['before']])['after'], ARRAY_FILTER_USE_BOTH);

        return $new === [] ? throw new DesignRefused('same_already') : $lines;
    }

    /**
     * What all steps of a wish come to. Only now it is known which price an offer has to stay under.
     * A size whose offer would not stay under its price keeps both as they are; the rest goes on.
     *
     * @param  array<string, array{kind: string, product_id: int, variant_id: int|null, before: int|null, after: int|null}>  $lines
     * @return array{array<string, array{kind: string, product_id: int, variant_id: int|null, before: int|null, after: int|null}>, list<string>} the lines, and the names of the sizes that were left out
     *
     * @throws DesignRefused
     */
    public function sum(array $lines): array
    {
        $lines = array_filter($lines, fn (array $line) => $line['before'] !== $line['after']);
        if ($lines === [] || count($lines) > self::MOST) {
            throw new DesignRefused($lines === [] ? 'same_already' : 'many_prices');
        }
        $over = [];
        foreach (Variant::query()->with('product')->whereKey(array_filter(array_column($lines, 'variant_id')))->get() as $size) {
            $price = isset($lines["price:$size->id"]) ? $lines["price:$size->id"]['after'] : $size->price;
            $offer = isset($lines["offer:$size->id"]) ? $lines["offer:$size->id"]['after'] : $size->offer_price;
            if ($offer !== null && $offer >= $price) {
                $over[] = trim("{$size->product->name} {$size->label()}");
                unset($lines["price:$size->id"], $lines["offer:$size->id"]);
                // To be shown with the new price, and not with the old one.
                if (($lines["show:$size->product_id"]['after'] ?? 0) === 1) {
                    unset($lines["show:$size->product_id"]);
                }
            }
        }

        return $lines === [] ? throw new DesignRefused('offer_over') : [$lines, $over];
    }

    /**
     * Does what stands on the screen, all of it or nothing.
     *
     * @throws DesignRefused
     */
    public function accept(int $turn): void
    {
        DB::transaction(function () use ($turn): void {
            Turn::query()->lockForUpdate()->findOrFail($turn);
            $offers = Offer::query()->where('turn_id', $turn)->where('state', 'open')->orderBy('id')->get();
            if ($offers->isEmpty()) {
                throw new DesignRefused('offer_gone');
            }
            if ($offers->contains(fn (Offer $one) => $one->isOld())) {
                throw new DesignRefused('offer_old');
            }

            // In one order for everybody, so two people never wait for each other.
            $products = Product::query()->with(['category', 'variants'])->whereKey($offers->pluck('product_id')->unique()->all())->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $sizes = Variant::query()->with('level')->where('active', true)->whereKey($offers->pluck('variant_id')->filter()->unique()->all())->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            foreach ($offers->groupBy('product_id') as $id => $some) {
                $product = $products->get($id) ?? throw new DesignRefused('offer_moved');
                $prices = [];
                $show = null;
                foreach ($some as $one) {
                    $size = $one->variant_id === null ? null : ($sizes->get($one->variant_id) ?? throw new DesignRefused('offer_moved'));
                    $now = match ($one->kind) {
                        'price' => $size?->price, 'offer' => $size?->offer_price, 'stock' => $size?->level->on_hand,
                        'show' => $product->status === 'live' ? 1 : 0,
                    };
                    if ($now !== $one->before) {
                        throw new DesignRefused('offer_moved');
                    }
                    if ($one->kind === 'show') {
                        $show = $one->after === 1;
                    } elseif ($size !== null && $one->kind !== 'stock') {
                        $prices[$size->id][$one->kind === 'price' ? 'price' : 'offer_price'] = $one->after;
                    }
                }
                foreach ($prices as $size => $new) {
                    $price = $new['price'] ?? $sizes->get($size)?->price;
                    $offer = array_key_exists('offer_price', $new) ? $new['offer_price'] : $sizes->get($size)?->offer_price;
                    // Somebody changed the other one of the two meanwhile.
                    if ($offer !== null && $offer >= $price) {
                        throw new DesignRefused('offer_moved');
                    }
                }
                if ($show === true && $product->openClaims() !== []) {
                    throw new DesignRefused('show_claims');
                }
                $this->sale->__invoke($product, array_map(fn (int $size) => [$sizes->get($size) ?? throw new DesignRefused('offer_moved'), $prices[$size]], array_keys($prices)), $show);
            }
            foreach ($offers->where('kind', 'stock')->sortBy('variant_id') as $one) {
                try {
                    $this->stock->count((int) $one->variant_id, (int) $one->before, (int) $one->after, Kind::Corrected);
                } catch (StockRefused) {
                    throw new DesignRefused('offer_moved');
                }
            }
            $this->end($turn, 'done');
        }, 3); // An order that is confirmed in the same moment takes the same rows in another order.
    }

    public function leave(int $turn): void
    {
        DB::transaction(function () use ($turn): void {
            Turn::query()->lockForUpdate()->findOrFail($turn);
            $this->end($turn, 'left');
        });
    }

    private function end(int $turn, string $state): void
    {
        Offer::query()->where('turn_id', $turn)->where('state', 'open')->update(['state' => $state]);
    }

    /**
     * @param  array<string, mixed>  $step
     * @return iterable<Product>
     */
    private function products(array $step): iterable
    {
        $which = $step['which'] ?? 'chosen';
        $ids = is_array($step['products'] ?? null) ? array_filter($step['products'], is_int(...)) : [];
        $query = Product::query()->with('variants.level')->orderBy('id')->limit(self::MOST + 1);
        $found = match (true) {
            $which === 'all' => $query->where('status', 'live')->get(),
            $which === 'category' && is_int($step['category'] ?? null) => $query->where('category_id', $step['category'])->get(),
            $which === 'chosen' && $ids !== [] => $query->whereKey($ids)->get(),
            default => throw new DesignRefused('which_product'),
        };

        // Never quietly only the first ones.
        return match (true) {
            $found->isEmpty() => throw new DesignRefused('which_product'),
            $found->count() > self::MOST => throw new DesignRefused('many_prices'),
            default => $found,
        };
    }

    /** @return iterable<Variant> */
    private function sizes(Product $product, mixed $size): iterable
    {
        if ($size === null) {
            return $product->variants;
        }
        $one = $product->variants->first(fn (Variant $variant) => $variant->id === $size);

        return $one === null ? throw new DesignRefused('which_product') : [$one];
    }

    private function money(int $from, mixed $how, mixed $amount, Amounts $said): int
    {
        $number = $said->take($amount);
        // Whole taka: nobody pays 17 poisha.
        $part = fn (int $sign): int => $number > 9000 ? throw new DesignRefused('percent') : intdiv($from * (10_000 + $sign * $number) + 500_000, 1_000_000) * 100;
        $new = match ($how) {
            'set' => $number,
            'less' => $from - $number,
            'more' => $from + $number,
            'less_percent' => $part(-1),
            'more_percent' => $part(1),
            default => throw new DesignRefused('step'),
        };

        return $new > 0 && $new <= Money::MOST ? $new : throw new DesignRefused('price_zero');
    }

    private function pieces(int $from, mixed $how, mixed $amount, Amounts $said): int
    {
        $number = $said->take($amount);
        if ($number % 100 !== 0) {
            throw new DesignRefused('number');
        }
        $number = intdiv($number, 100);
        $new = match ($how) {
            'set' => $number, 'less' => $from - $number, 'more' => $from + $number, default => throw new DesignRefused('step')
        };

        return $new >= 0 && $new <= self::PIECES ? $new : throw new DesignRefused('pieces');
    }
}
