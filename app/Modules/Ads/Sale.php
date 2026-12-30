<?php

namespace App\Modules\Ads;

use App\Modules\Orders\Models\Order;
use Illuminate\Support\Facades\DB;

/** An order in the words that ad accounts understand. The browser and our server say the same, with the same id. */
final class Sale
{
    /**
     * @param  list<array{id: string, quantity: int, price: float}>  $goods
     * @param  array<string, string>  $visit
     * @param  string|null  $phone  only if the owner lets us match buyers
     */
    private function __construct(
        public readonly string $id,
        public readonly int $at,
        public readonly float $value,
        public readonly array $goods,
        public readonly array $visit,
        public readonly ?string $phone,
        public readonly ?string $name,
    ) {}

    /** @param array<string, string> $visit */
    public static function of(Order $order, array $visit = [], bool $match = false): self
    {
        // Only if the shop does it now and also did when this buyer ordered.
        $match = $match && ($visit['match'] ?? '') === 'yes';
        if (! $match) {
            unset($visit['ip']);
        }

        $goods = DB::table('order_lines')->join('variants', 'variants.id', '=', 'order_lines.variant_id')->where('order_lines.order_id', $order->id)
            ->orderBy('order_lines.id')->get(['variants.product_id', 'order_lines.quantity', 'order_lines.price'])
            ->map(fn ($line) => ['id' => (string) $line->product_id, 'quantity' => (int) $line->quantity, 'price' => $line->price / 100]);

        return new self(self::idOf($order), (int) $order->created_at->timestamp, $order->total / 100, array_values($goods->all()), $visit, $match ? $order->phone : null, $match ? $order->name : null);
    }

    /** @return array<string, mixed> */
    public function inBrowser(): array
    {
        return ['name' => 'Purchase', 'id' => $this->id, 'value' => $this->value, 'goods' => $this->goods];
    }

    /** Made from the secret of the order, so the same everywhere, and the secret cannot be read from it. */
    public static function idOf(Order $order): string
    {
        return substr(hash('sha256', "ad event of $order->token"), 0, 32);
    }
}
