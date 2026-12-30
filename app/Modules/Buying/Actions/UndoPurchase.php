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

/** A purchase that was written wrong: goods, cost, due and its first payment go back. Both stay to be seen. */
final class UndoPurchase
{
    public function __construct(private readonly StockBook $stock, private readonly AuditLog $audit) {}

    /** @throws BuyingRefused */
    public function __invoke(int $purchaseId, string $why): Purchase
    {
        return DB::transaction(function () use ($purchaseId, $why): Purchase {
            $purchase = Purchase::query()->lockForUpdate()->findOrFail($purchaseId);
            if ($purchase->undone_at !== null) {
                throw new BuyingRefused('undone');
            }
            if (SentBack::of($purchase) !== []) {
                throw new BuyingRefused('part');
            }

            foreach ($purchase->lines()->orderBy('variant_id')->get() as $line) {
                try {
                    $this->stock->move($line->variant_id, Kind::SentBack, -$line->quantity, ref: ['purchase', $purchase->id], totalCost: $line->amount + $line->share);
                } catch (StockRefused) {
                    throw new BuyingRefused('short', $line->variant_id);
                }
            }

            $owed = $purchase->total() - $purchase->paid;
            if ($purchase->supplier_id !== null && $owed !== 0) {
                SupplierMove::query()->create([
                    'supplier_id' => $purchase->supplier_id, 'kind' => 'undo', 'amount' => -$owed,
                    'purchase_id' => $purchase->id, 'day' => $purchase->day, 'by_name' => History::person(),
                ]);
            }

            $purchase->update(['undone_at' => now(), 'undone_why' => $why, 'undone_by' => History::person()]);
            $this->audit->write('purchase.undone', $purchase, null, ['why' => $why, 'total' => $purchase->total()]);

            return $purchase->refresh();
        }, 3);
    }
}
