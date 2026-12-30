<?php

namespace App\Modules\Buying\Http;

use App\Modules\Buying\BuyingRefused;
use App\Modules\Catalogue\Models\Variant;
use App\Support\Day;
use App\Support\Money;
use Illuminate\Validation\ValidationException;

/** What forms about buying have in common: money, days and why something was refused. */
final class BuyingInput
{
    public const WAYS = ['cash', 'bkash', 'nagad', 'rocket', 'bank'];

    public static function money(string $field, ?string $typed, bool $mayBeZero = true): int
    {
        $amount = trim((string) $typed) === '' && $mayBeZero ? 0 : Money::read($typed);
        if ($amount === null || ($amount === 0 && ! $mayBeZero)) {
            throw ValidationException::withMessages([$field => __('products.money_wrong')]);
        }

        return $amount;
    }

    /** A day that has begun. Older than two years is a slip of the hand. */
    public static function day(string $field, ?string $typed): string
    {
        $start = Day::start($typed);
        if ($start === null || $start->isFuture() || $start->lessThan(now()->subYears(2))) {
            throw ValidationException::withMessages([$field => __('buying.day_wrong')]);
        }

        return Day::first($start);
    }

    public static function today(): string
    {
        return now('Asia/Dhaka')->format('Y-m-d');
    }

    public static function why(BuyingRefused $e): string
    {
        $size = $e->variantId === null ? null : Variant::query()->with('product')->find($e->variantId);
        $name = $size === null ? '' : implode(', ', array_filter([$size->product->name, $size->label()]));

        return __("buying.refused.$e->reason", ['name' => $name]);
    }
}
