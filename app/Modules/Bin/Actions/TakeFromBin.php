<?php

namespace App\Modules\Bin\Actions;

use App\Modules\Bin\BinKind;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\PhotoStore;
use App\Modules\Orders\Actions\History;
use App\Modules\Orders\Models\Order;
use App\Modules\Shopfront\Models\LandingPage;
use App\Support\Audit\AuditLog;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Out of the bin: back to where it was, or gone before its time. */
final class TakeFromBin
{
    public function __construct(private readonly AuditLog $audit, private readonly PhotoStore $photos) {}

    /** It comes back hidden, off or cancelled. Somebody looks at it before buyers do. */
    public function back(BinKind $kind, int $id): int
    {
        try {
            return DB::transaction(function () use ($kind, $id): int {
                $found = $this->find($kind, $id);
                $found->forceFill(['binned_at' => null])->save();
                $found instanceof Order
                    ? History::add($found, 'unbinned')
                    : $this->audit->write($kind === BinKind::Products ? 'product.unbinned' : 'landing.unbinned', $found, null, ['name' => $found instanceof Product ? $found->name : $found->headline]);

                return $found->id;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['bin' => __('bin.no.slug')]);
        }
    }

    /** @return bool false = books still need it, so it is only out of sight */
    public function drop(BinKind $kind, int $id): bool
    {
        [$gone, $paths] = DB::transaction(function () use ($kind, $id): array {
            $found = $this->find($kind, $id);
            // No name or phone of a buyer stays behind here.
            $this->audit->write("bin.emptied.$kind->value", $found, match (true) {
                $found instanceof Order => ['number' => $found->number],
                $found instanceof Product => ['name' => $found->name],
                default => ['slug' => $found->slug],
            });
            $row = DB::selectOne('select gone, array_to_json(paths) as paths from empty_from_bin(?, ?)', [$kind->value, $id]);

            return [(bool) $row->gone, json_decode($row->paths ?? '[]', true)];
        });

        foreach ($paths as $path) {
            $this->photos->drop($path);
        }

        return $gone;
    }

    private function find(BinKind $kind, int $id): Order|Product|LandingPage
    {
        return match ($kind) {
            BinKind::Orders => Order::inBin()->lockForUpdate()->findOrFail($id),
            BinKind::Products => Product::inBin()->lockForUpdate()->findOrFail($id),
            BinKind::Pages => LandingPage::inBin()->lockForUpdate()->findOrFail($id),
        };
    }
}
