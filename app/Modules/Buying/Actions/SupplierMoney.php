<?php

namespace App\Modules\Buying\Actions;

use App\Modules\Buying\BuyingRefused;
use App\Modules\Buying\Models\Supplier;
use App\Modules\Buying\Models\SupplierMove;
use App\Modules\Orders\Actions\History;
use Illuminate\Database\UniqueConstraintViolationException;

/** Money between the shop and a supplier that does not belong to a new purchase. */
final class SupplierMoney
{
    /**
     * @param  'opening'|'corrected'|'payment'  $kind
     * @param  int  $amount  over zero when the shop owes more after it
     *
     * @throws BuyingRefused
     */
    public function __invoke(Supplier $supplier, string $kind, int $amount, string $day, ?string $how, ?string $note, string $onceKey): SupplierMove
    {
        $same = fn (): ?SupplierMove => SupplierMove::query()->where('once_key', $onceKey)->first();

        $row = ['supplier_id' => $supplier->id, 'kind' => $kind, 'amount' => $amount, 'day' => $day, 'how' => $kind === 'payment' ? $how : null, 'note' => $note];
        // The same form twice says the same. Anything else was put right in between and must not vanish.
        $only = fn (SupplierMove $before): SupplierMove => $before->only(array_keys($row)) === $row ? $before : throw new BuyingRefused('twice');

        try {
            return ($before = $same()) === null ? SupplierMove::query()->create([...$row, 'once_key' => $onceKey, 'by_name' => History::person()]) : $only($before);
        } catch (UniqueConstraintViolationException $e) {
            return $only($same() ?? throw $e);
        }
    }
}
