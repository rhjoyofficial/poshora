<?php

namespace App\Modules\Couriers\Http;

use App\Http\Controllers\Controller;
use App\Modules\Couriers\Enums\CourierName;
use App\Modules\Couriers\Jobs\AskParcel;
use App\Modules\Couriers\Models\CourierAccount;
use App\Modules\Couriers\Models\CourierMessage;
use App\Modules\Couriers\Models\Parcel;
use App\Modules\Couriers\Outside\Line;
use App\Modules\Shops\Models\Shop;
use App\Support\Tenancy\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Where couriers write to. A message is only a knock: it says which parcel has news,
 * and we then ask the courier ourselves. So a false message can do no more than
 * make us ask once.
 */
final class DoorController extends Controller
{
    private const MOST_BYTES = 65536;

    /** Pathao wants this word back when the address is set up. It is the same for everybody. */
    private const PATHAO_HEADER = 'X-Pathao-Merchant-Webhook-Integration-Secret';

    public function __invoke(Request $request, string $door, Tenant $tenant): JsonResponse
    {
        $found = DB::selectOne('select * from courier_door(?)', [hash('sha256', $door)]);
        $shop = $found === null ? null : Shop::query()->whereKey((int) $found->shop_id)->first();
        abort_if($shop === null, 404);

        return $tenant->run($shop, fn () => $this->hear($request, CourierAccount::query()->whereKey((int) $found->id)->firstOrFail()));
    }

    private function hear(Request $request, CourierAccount $account): JsonResponse
    {
        $text = (string) $request->getContent();
        abort_if(strlen($text) > self::MOST_BYTES, 413);
        $body = json_decode($text, true, 8);
        abort_unless(is_array($body), 400);

        $pathao = $account->courier === CourierName::Pathao;
        if ($pathao && ($body['event'] ?? null) === 'webhook_integration') {
            return $this->thanks($request, true);
        }
        abort_unless($this->isThem($request, $account), 401);

        if ($account->heard_at === null || $account->heard_at->diffInSeconds(now()) > 60) {
            $account->update(['heard_at' => now()]);
        }

        $about = Line::sign($body['consignment_id'] ?? $body['tracking_number'] ?? null);
        $ref = Line::sign($body['invoice'] ?? $body['merchant_order_id'] ?? $body['invoice_number'] ?? null);
        $parcel = $about === null && $ref === null ? null : Parcel::query()->alive()->where('account_id', $account->id)
            ->where(fn ($query) => $query->when($about !== null, fn ($q) => $q->orWhere('outside_id', $about))->when($ref !== null, fn ($q) => $q->orWhere('ref', $ref)))
            ->first();

        $isNew = CourierMessage::query()->insertOrIgnore([
            'shop_id' => $account->shop_id, 'account_id' => $account->id, 'key' => hash('sha256', $text),
            'about' => $about ?? $ref, 'said' => Line::sign($body['status'] ?? $body['event'] ?? $body['order_status'] ?? null), 'known' => $parcel !== null,
        ]) === 1;

        if ($isNew && $parcel !== null && $parcel->state !== 'booking') {
            // The first knock is answered at once. A drum roll waits for the clock. Whoever
            // sets the time may ask, so it does not matter how slow the courier is.
            $first = Parcel::query()->whereKey($parcel->id)->where(fn ($q) => $q->whereNull('knocked_at')->orWhere('knocked_at', '<', now()->subSeconds(20)))
                ->update(['knocked_at' => now(), 'next_ask_at' => now()->addMinutes(5)]) === 1;
            if ($first) {
                AskParcel::dispatch($account->shop_id, $parcel->id);
            } else {
                Parcel::query()->whereKey($parcel->id)->update(['next_ask_at' => now()->addSeconds(30)]);
            }
        }

        return $this->thanks($request, $pathao);
    }

    private function isThem(Request $request, CourierAccount $account): bool
    {
        return match ($account->courier) {
            CourierName::Steadfast => hash_equals("Bearer $account->door_secret", (string) $request->header('Authorization')),
            CourierName::Pathao => hash_equals($account->door_secret, (string) $request->header('X-Pathao-Signature')),
            // RedX sends nothing to know them by. The secret address is all there is.
            CourierName::Redx => true,
        };
    }

    private function thanks(Request $request, bool $pathao): JsonResponse
    {
        if (! $pathao) {
            return response()->json(['status' => 'success']);
        }
        $word = (string) $request->header(self::PATHAO_HEADER);
        $word = preg_match('/^[0-9a-f\-]{36}$/iD', $word) === 1 ? $word : (string) config('poshora.couriers.pathao_word');

        return response()->json(['status' => 'success'], 202, [self::PATHAO_HEADER => $word]);
    }
}
