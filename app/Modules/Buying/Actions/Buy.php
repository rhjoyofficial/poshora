<?php

namespace App\Modules\Buying\Actions;

use App\Modules\Buying\BuyingRefused;
use App\Modules\Buying\Models\Purchase;
use App\Modules\Buying\Models\PurchaseLine;
use App\Modules\Buying\Models\Supplier;
use App\Modules\Buying\Models\SupplierMove;
use App\Modules\Catalogue\Models\Variant;
use App\Modules\Orders\Actions\History;
use App\Modules\Stock\Enums\Kind;
use App\Modules\Stock\StockBook;
use App\Support\Shares;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/** Goods came in: the stock, its cost and what the shop owes change together or not at all. */
final class Buy
{
    public function __construct(private readonly StockBook $stock) {}

    /**
     * @param  array{day: string, supplier_id: int|null, transport: int, paid: int, how: string|null, bill: string|null, note: string|null}  $head
     * @param  array<int, array{quantity: int, amount: int}>  $lines  variant id => pieces, and the money for all of them
     *
     * @throws BuyingRefused
     */
    public function __invoke(array $head, array $lines, string $onceKey): Purchase
    {
        $same = fn (): ?Purchase => Purchase::query()->where('once_key', $onceKey)->first();

        try {
            return ($before = $same()) === null ? DB::transaction(fn () => $this->write($head, $lines, $onceKey), 3) : $this->only($before, $head, $lines);
        } catch (UniqueConstraintViolationException $e) {
            // The same form came twice at one moment. The other one was first.
            return $this->only($same() ?? throw $e, $head, $lines);
        }
    }

    /**
     * The same form twice says the same. Anything else was put right in between and must not vanish.
     *
     * @param  array{day: string, supplier_id: int|null, transport: int, paid: int, how: string|null, bill: string|null, note: string|null}  $head
     * @param  array<int, array{quantity: int, amount: int}>  $lines
     */
    private function only(Purchase $before, array $head, array $lines): Purchase
    {
        ksort($lines);
        $was = $before->lines()->orderBy('variant_id')->get()->mapWithKeys(fn (PurchaseLine $line) => [$line->variant_id => ['quantity' => $line->quantity, 'amount' => $line->amount]])->all();
        $head['how'] = $head['paid'] > 0 ? $head['how'] : null;

        return $was === $lines && $before->only(array_keys($head)) === $head ? $before : throw new BuyingRefused('twice');
    }

    /**
     * @param  array{day: string, supplier_id: int|null, transport: int, paid: int, how: string|null, bill: string|null, note: string|null}  $head
     * @param  array<int, array{quantity: int, amount: int}>  $lines
     */
    private function write(array $head, array $lines, string $onceKey): Purchase
    {
        // Always in the same order, so two purchases cannot wait for each other.
        ksort($lines);
        $goods = array_sum(array_column($lines, 'amount'));
        $total = $goods + $head['transport'];
        if ($head['paid'] > $total || ($head['supplier_id'] === null && $head['paid'] !== $total)) {
            throw new BuyingRefused('paid');
        }
        $supplier = $head['supplier_id'] === null ? null : Supplier::query()->findOrFail($head['supplier_id']);
        $variants = Variant::query()->with('product')->where('active', true)->whereHas('product', fn ($product) => $product->whereNull('binned_at'))->findOrFail(array_keys($lines))->keyBy('id');

        $purchase = Purchase::query()->create([
            ...$head, 'once_key' => $onceKey, 'goods' => $goods,
            'how' => $head['paid'] > 0 ? $head['how'] : null, 'by_name' => History::person(),
        ]);

        $shares = Shares::of($head['transport'], array_map(fn (array $line) => $line['amount'], $lines));
        foreach ($lines as $id => $line) {
            $variant = $variants[$id];
            PurchaseLine::query()->create([
                'purchase_id' => $purchase->id, 'variant_id' => $id, 'name' => $variant->product->name, 'label' => $variant->label(),
                'quantity' => $line['quantity'], 'amount' => $line['amount'], 'share' => $shares[$id],
            ]);
            $this->stock->move($id, Kind::Bought, $line['quantity'], ref: ['purchase', $purchase->id], totalCost: $line['amount'] + $shares[$id]);
        }

        if ($supplier !== null) {
            $say = fn (string $kind, int $amount, ?string $how = null) => $amount === 0 ? null : SupplierMove::query()->create([
                'supplier_id' => $supplier->id, 'kind' => $kind, 'amount' => $amount, 'purchase_id' => $purchase->id,
                'day' => $head['day'], 'how' => $how, 'by_name' => History::person(),
            ]);
            $say('purchase', $total);
            $say('payment', -$head['paid'], $head['how']);
        }

        return $purchase->refresh();
    }
}
