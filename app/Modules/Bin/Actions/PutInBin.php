<?php

namespace App\Modules\Bin\Actions;

use App\Modules\Bin\BinKind;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Couriers\Models\Parcel;
use App\Modules\Orders\Actions\History;
use App\Modules\Orders\Actions\MoveOrder;
use App\Modules\Orders\Enums\OrderState;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\OrderRefused;
use App\Modules\Shopfront\Models\LandingPage;
use App\Support\Audit\AuditLog;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Takes a thing out of every list. It can be brought back for thirty days. */
final class PutInBin
{
    public function __construct(private readonly AuditLog $audit, private readonly MoveOrder $move) {}

    /** @return string how the thing is called */
    public function __invoke(BinKind $kind, int $id, ?int $seen): string
    {
        try {
            return DB::transaction(fn () => match ($kind) {
                BinKind::Orders => $this->order($id, $seen),
                BinKind::Products => $this->product($id, $seen),
                BinKind::Pages => $this->page($id),
            }, 3);
        } catch (QueryException $e) {
            throw match ($e->getCode()) {
                'PS004' => self::no('stock'),
                'PS011' => self::no('money'),
                default => $e,
            };
        }
    }

    private function order(int $id, ?int $seen): string
    {
        $order = Order::query()->lockForUpdate()->findOrFail($id);
        if ($order->version !== $seen) {
            throw self::no('old_page');
        }
        if (! in_array($order->state, [OrderState::New, OrderState::Cancelled], true)) {
            throw self::no('step');
        }
        if ($order->payments()->exists() || Parcel::query()->where('order_id', $order->id)->exists()) {
            throw self::no('money');
        }
        if ($order->state === OrderState::New) {
            try {
                // Gives the coupon back, as every cancelled order does.
                $order = ($this->move)($order->id, OrderState::Cancelled, $order->version);
            } catch (OrderRefused) {
                throw self::no('old_page');
            }
        }
        $order->forceFill(['binned_at' => now()])->save();
        History::add($order, 'binned');

        return __('ui.order.number', ['number' => $order->number]);
    }

    private function product(int $id, ?int $seen): string
    {
        $product = Product::query()->lockForUpdate()->findOrFail($id);
        if ($product->version !== $seen) {
            throw self::no('old_page');
        }
        $before = $product->status;
        $product->forceFill(['status' => 'draft', 'binned_at' => now(), 'version' => $product->version + 1])->save();
        $this->audit->write('product.binned', $product, ['status' => $before], ['name' => $product->name]);

        return $product->name;
    }

    private function page(int $id): string
    {
        $page = LandingPage::query()->lockForUpdate()->findOrFail($id);
        $before = $page->only(['slug', 'headline', 'live']);
        $page->forceFill(['live' => false, 'binned_at' => now()])->save();
        $this->audit->write('landing.binned', $page, $before);

        return $page->headline;
    }

    private static function no(string $why): ValidationException
    {
        return ValidationException::withMessages(['bin' => __("bin.no.$why")]);
    }
}
