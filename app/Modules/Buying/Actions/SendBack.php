<?php

namespace App\Modules\Buying\Actions;

use App\Modules\Buying\BuyingRefused;
use App\Modules\Buying\Models\Purchase;
use App\Modules\Buying\Models\SupplierMove;
use App\Modules\Buying\SentBack;
use App\Modules\Orders\Actions\History;
use App\Modules\Stock\Enums\Kind;
use App\Modules\Stock\StockBook;
use App\Modules\Stock\StockRefused;
use App\Support\Audit\AuditLog;
use Illuminate\Support\Facades\DB;

/** Some of the goods go back to where they came from. The transport was spent and stays a cost. */
final class SendBack
{
    public function __construct(private readonly StockBook $stock, private readonly AuditLog $audit) {}

    /**
     * @param  array<int, int>  $pieces  variant id => pieces
     * @param  int  $seen  how many had gone back when the page was opened
     *
     * @throws BuyingRefused
     */
    public function __invoke(int $purchaseId, array $pieces, int $seen, string $day): Purchase
    {
        ksort($pieces);

        return DB::transaction(function () use ($purchaseId, $pieces, $seen, $day): Purchase {
            $purchase = Purchase::query()->with('lines')->lockForUpdate()->findOrFail($purchaseId);
            if ($purchase->undone_at !== null) {
                throw new BuyingRefused('undone');
            }
            $gone = SentBack::of($purchase);
            // The same form sent twice stops here too.
            if (array_sum(array_column($gone, 'pieces')) !== $seen) {
                throw new BuyingRefused('changed');
            }

            $lines = $purchase->lines->keyBy('variant_id');
            $money = 0;
            foreach ($pieces as $id => $count) {
                $line = $lines->get($id);
                $before = $gone[$id] ?? ['pieces' => 0, 'amount' => 0];
                if ($line === null || $count < 1 || $line->quantity < $before['pieces'] + $count) {
                    throw new BuyingRefused('pieces', $id);
                }
                $worth = SentBack::worth($line->amount, $line->quantity, $before['amount'], $before['pieces'], $count);
                try {
                    $this->stock->move($id, Kind::SentBack, -$count, ref: ['purchase', $purchase->id], totalCost: $worth);
                } catch (StockRefused) {
                    throw new BuyingRefused('short', $id);
                }
                $money += $worth;
            }

            if ($purchase->supplier_id !== null && $money > 0) {
                SupplierMove::query()->create([
                    'supplier_id' => $purchase->supplier_id, 'kind' => 'sent_back', 'amount' => -$money,
                    'purchase_id' => $purchase->id, 'day' => $day, 'by_name' => History::person(),
                ]);
            }
            $this->audit->write('purchase.sent_back', $purchase, null, ['pieces' => $pieces, 'amount' => $money]);

            return $purchase;
        }, 3);
    }
}
