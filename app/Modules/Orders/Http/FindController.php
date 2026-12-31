<?php

namespace App\Modules\Orders\Http;

use App\Http\Controllers\Controller;
use App\Modules\Catalogue\Http\ProductController;
use App\Modules\Orders\Enums\OrderState;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\Tag;
use App\Modules\Orders\OrderList;
use App\Support\Phone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Finds an order from every page: by its number, a phone, a name, the code on a parcel or a tag. */
final class FindController extends Controller
{
    private const MOST = 8;

    public function __invoke(Request $request, OrderList $list): JsonResponse
    {
        $search = ProductController::searched($request);
        $found = $search === '' ? [] : array_slice($list->page(OrderState::cases(), $search)->items(), 0, self::MOST);
        $tag = $search === '' ? null : Tag::query()->where('kind', 'order')->whereRaw('lower(name) = lower(?)', [$search])->first();

        return response()->json([
            'orders' => array_map(fn (Order $one) => [
                'id' => $one->id, 'number' => $one->number, 'name' => $one->name, 'phone' => Phone::local($one->phone),
                'state' => $one->state->value, 'at' => $one->created_at->toIso8601String(), 'total' => $one->total,
            ], $found),
            'tag' => $tag?->only('id', 'name'),
        ]);
    }
}
