<?php

namespace App\Modules\Shopfront;

use App\Modules\Catalogue\Models\Photo;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\Variant;
use Illuminate\Support\Str;

/** One product as a list shows it. */
final class Card
{
    /**
     * @param  int  $price  the lowest, in poisha
     * @param  bool  $from  other sizes cost more
     * @param  int|null  $was  the price before the offer
     */
    public function __construct(
        public readonly ?string $url,
        public readonly string $name,
        public readonly string $note,
        public readonly int $price,
        public readonly bool $from,
        public readonly ?int $was,
        public readonly bool $out,
        public readonly ?Picture $picture,
    ) {}

    public static function of(Product $product): self
    {
        $prices = $product->variants->map(fn (Variant $v) => $v->offer_price ?? $v->price);
        $cheapest = $product->variants->sortBy(fn (Variant $v) => $v->offer_price ?? $v->price)->first();
        $photo = $product->photos->first();

        return new self(
            "/product/$product->id",
            $product->name,
            Str::limit(trim((string) strtok((string) $product->description, "\n")), 60),
            (int) $prices->min(),
            $prices->min() !== $prices->max(),
            $cheapest?->offer_price === null ? null : $cheapest->price,
            $product->variants->every(fn (Variant $v) => $v->free() === 0),
            $photo instanceof Photo ? Picture::of($photo->path, $photo->width, $photo->height) : null,
        );
    }
}
