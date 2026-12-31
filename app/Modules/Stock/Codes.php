<?php

namespace App\Modules\Stock;

use App\Modules\Catalogue\Models\Variant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/** From what a scanner reads to a size, and back. */
final class Codes
{
    public const SHAPE = '/^[A-Za-z0-9._\/+-]{3,48}$/D';

    public static function find(string $code): ?Variant
    {
        $code = trim($code);
        if ($code === '' || mb_strlen($code) > 60) {
            return null;
        }
        $in = fn () => self::inUse()->with(['level', 'product.photos']);

        // Many shops print their own code under the bars already.
        return $in()->whereNotNull('barcode')->whereRaw('upper(barcode) = upper(?)', [$code])->first() ?? $in()->whereRaw('lower(sku) = lower(?)', [$code])->first();
    }

    /**
     * A size out of use or in the bin gives its code away: a scan does not find it there either.
     *
     * @return bool false when another size has this code, under its bars or as its own
     */
    public static function give(Variant $variant, ?string $code): bool
    {
        try {
            return DB::transaction(function () use ($variant, $code): bool {
                if ($code !== null) {
                    if (self::inUse()->whereKeyNot($variant->id)->whereRaw('lower(sku) = lower(?)', [$code])->exists()) {
                        return false;
                    }
                    Variant::query()->whereRaw('upper(barcode) = upper(?)', [$code])->whereNotIn('id', self::inUse()->select('id'))->whereKeyNot($variant->id)->update(['barcode' => null]);
                }

                return $variant->update(['barcode' => $code]);
            });
        } catch (UniqueConstraintViolationException) {
            $variant->refresh();

            return false;
        }
    }

    /** @return Builder<Variant> */
    private static function inUse(): Builder
    {
        return Variant::query()->where('active', true)->whereHas('product', fn ($product) => $product->whereNull('binned_at'));
    }

    /** A size without a code gets one of ours when its label is printed. */
    public static function own(Variant $variant): string
    {
        foreach (['', '-1', '-2', '-3'] as $end) {
            if ($variant->barcode !== null) {
                break;
            }
            self::give($variant, sprintf('P%05d', $variant->id).$end);
        }

        return (string) $variant->barcode;
    }
}
