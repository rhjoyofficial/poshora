<?php

namespace App\Modules\Orders;

use App\Modules\Catalogue\Models\Variant;
use App\Modules\Orders\Models\Coupon;
use App\Modules\Shopfront\Models\ShopFront;

/**
 * The price of a basket, worked out here from the saved records. The page and
 * the order use the same sum, so they cannot differ.
 */
final class Quote
{
    /**
     * @param  list<QuoteLine>  $lines
     * @param  bool  $gone  something in the basket is no longer sold
     */
    private function __construct(
        public readonly array $lines,
        public readonly bool $gone,
        public readonly int $subtotal,
        public readonly int $discount,
        public readonly ?int $delivery,
        public readonly ?Coupon $coupon,
        public readonly ?string $couponProblem,
    ) {}

    public static function make(Basket $basket, ShopFront $front, ?string $area = null, ?string $code = null): self
    {
        $variants = Variant::query()
            ->with(['level', 'product.photos'])
            ->whereKey(array_keys($basket->lines))
            ->where('active', true)
            ->whereHas('product', fn ($product) => $product->where('status', 'live'))
            ->get()->keyBy('id');

        $lines = [];
        foreach ($basket->lines as $id => $pieces) {
            $variant = $variants->get($id);
            if ($variant !== null) {
                $lines[] = new QuoteLine($variant, $pieces, $variant->offer_price ?? $variant->price, $variant->free());
            }
        }

        $subtotal = array_sum(array_map(fn (QuoteLine $line) => $line->total(), $lines));
        [$coupon, $problem] = self::coupon($code, $subtotal);
        $discount = $coupon?->takesOff($subtotal) ?? 0;

        $charge = match ($area) {
            'dhaka' => $front->delivery_dhaka,
            'outside' => $front->delivery_outside,
            default => null,
        };
        // The free limit looks at what the buyer really pays for the goods.
        $free = $front->free_from !== null && $subtotal - $discount >= $front->free_from;

        return new self($lines, count($lines) < count($basket->lines), $subtotal, $discount,
            $charge !== null && $free ? 0 : $charge, $coupon, $problem);
    }

    public function total(): int
    {
        return $this->subtotal - $this->discount + ($this->delivery ?? 0);
    }

    public function hasProblem(): bool
    {
        foreach ($this->lines as $line) {
            if ($line->short()) {
                return true;
            }
        }

        return $this->gone || $this->lines === [];
    }

    /** @return array{Coupon|null, string|null} */
    private static function coupon(?string $code, int $subtotal): array
    {
        if ($code === null || $code === '') {
            return [null, null];
        }

        $coupon = Coupon::query()->usable()->where('code', $code)->first();

        return match (true) {
            $coupon === null => [null, 'unknown'],
            $subtotal < $coupon->least_total => [null, 'least'],
            default => [$coupon, null],
        };
    }
}
