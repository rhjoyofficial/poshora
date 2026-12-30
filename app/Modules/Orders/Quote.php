<?php

namespace App\Modules\Orders;

use App\Modules\Catalogue\Models\Variant;
use App\Modules\Orders\Models\Coupon;
use App\Modules\Shopfront\Models\ShopFront;
use App\Support\Counter;
use App\Support\Network;
use App\Support\Tenancy\Tenant;

/**
 * The price of a basket, worked out here from the saved records. The page and
 * the order use the same sum, so they cannot differ.
 */
final class Quote
{
    // High enough for typing errors of many people behind one address of a mobile network.
    private const WRONG_CODES_AN_HOUR = 60;

    private const COUNTED = 'wrong-code-counted';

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

        return new self($lines, count($lines) < count($basket->lines), $subtotal, $discount,
            self::charge($front, $area, $subtotal - $discount), $coupon, $problem);
    }

    /** @param int $goods what the buyer really pays for the goods; the free limit looks at that */
    private static function charge(ShopFront $front, ?string $area, int $goods): ?int
    {
        $charge = match ($area) {
            'dhaka' => $front->delivery_dhaka,
            'outside' => $front->delivery_outside,
            default => null,
        };

        return $charge !== null && $front->free_from !== null && $goods >= $front->free_from ? 0 : $charge;
    }

    /** The same basket and the same code, sent to another area. */
    public function to(ShopFront $front, string $area): self
    {
        return new self($this->lines, $this->gone, $this->subtotal, $this->discount,
            self::charge($front, $area, $this->subtotal - $this->discount), $this->coupon, $this->couponProblem);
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

        // Every page that takes a code comes through here, so nobody can try
        // thousands of them until one works.
        $key = 'wrong-codes:'.app(Tenant::class)->requireShopId().':'.Network::of((string) request()->ip());

        if (Counter::now($key) >= self::WRONG_CODES_AN_HOUR) {
            return [null, 'wait'];
        }

        $coupon = Coupon::query()->usable()->where('code', $code)->first();

        // A code that has ended is not a guess: it may stand in an advert that thousands
        // still see. And one tap counts once, however often it asks for the sum.
        if ($coupon === null && ! request()->attributes->has(self::COUNTED) && Coupon::query()->where('code', $code)->doesntExist()) {
            request()->attributes->set(self::COUNTED, true);
            Counter::hit($key, 3600);
        }

        return match (true) {
            $coupon === null => [null, 'unknown'],
            $subtotal < $coupon->least_total => [null, 'least'],
            default => [$coupon, null],
        };
    }
}
