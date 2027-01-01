<?php

namespace App\Modules\Posters;

use App\Modules\Catalogue\Claims;
use App\Modules\Catalogue\Models\Photo;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Shopfront\Card;
use App\Support\Words;
use Illuminate\Validation\ValidationException;

/**
 * What stands on an ad picture. The picture is drawn in the browser, because only a browser puts
 * Bangla letters together the right way. Name and price come from here and are never typed.
 */
final class Poster
{
    /** A line that is longer is not read. */
    public const LINE = 60;

    public static function product(int $id): ?Product
    {
        return Product::query()->where('status', 'live')->with(['photos', 'variants.level'])->find($id);
    }

    /** @return array{id: int, name: string, price: int, from: bool, was: int|null, photos: list<array{id: int, url: string, width: int, height: int}>, seen: string} */
    public static function facts(Product $product): array
    {
        $card = Card::of($product);

        return [
            'id' => $product->id, 'name' => $product->name, 'price' => $card->price, 'from' => $card->from, 'was' => $card->was,
            'photos' => array_values($product->photos->map(fn (Photo $one) => ['id' => $one->id, 'url' => $one->url(320), 'width' => $one->width, 'height' => $one->height])->all()),
            'seen' => self::stamp($card),
        ];
    }

    /**
     * Nobody takes a picture with an old price, or with words that would have to be proved.
     *
     * @throws ValidationException
     */
    public static function check(int $id, string $seen, ?string $line): Product
    {
        $product = self::product($id) ?? throw ValidationException::withMessages(['product' => __('posters.gone')]);
        if (! hash_equals(self::stamp(Card::of($product)), $seen)) {
            throw ValidationException::withMessages(['seen' => __('posters.changed')]);
        }
        $claims = Claims::flat(array_diff_key(Claims::in($product->name, self::clean($line)), array_flip($product->papers ?? [])));
        if ($claims !== []) {
            throw ValidationException::withMessages(['line' => __('posters.claims', ['words' => implode(', ', $claims)])]);
        }

        return $product;
    }

    public static function clean(?string $line): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', Words::clean((string) $line)));
    }

    private static function stamp(Card $card): string
    {
        return substr(sha1(json_encode([$card->name, $card->price, $card->from, $card->was], JSON_THROW_ON_ERROR)), 0, 16);
    }
}
