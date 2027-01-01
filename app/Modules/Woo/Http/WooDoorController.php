<?php

namespace App\Modules\Woo\Http;

use App\Http\Controllers\Controller;
use App\Modules\Shops\Models\Shop;
use App\Modules\Woo\Models\WooShop;
use App\Support\Tenancy\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Where the WooCommerce shop of a seller writes to. */
final class WooDoorController extends Controller
{
    private const MOST_BYTES = 1_048_576;

    /** The keys, once, after somebody said yes over there. They are not used before the owner has come back. */
    public function keys(Request $request, string $word, Tenant $tenant): JsonResponse
    {
        $shop = $this->shop('woo_word', $word);
        $body = json_decode((string) $request->getContent(), true, 4);
        $key = is_array($body) ? $body['consumer_key'] ?? null : null;
        $secret = is_array($body) ? $body['consumer_secret'] ?? null : null;
        abort_unless(is_string($key) && is_string($secret) && preg_match('/^ck_[a-zA-Z0-9]{20,80}$/D', $key) === 1 && preg_match('/^cs_[a-zA-Z0-9]{20,80}$/D', $secret) === 1 && ($body['key_permissions'] ?? null) === 'read_write', 400);

        $tenant->run($shop, function () use ($word, $key, $secret): void {
            DB::transaction(function () use ($word, $key, $secret): void {
                $woo = WooShop::query()->where('word_hash', hash('sha256', $word))->lockForUpdate()->first();
                // The same word a second time at the same moment.
                abort_if($woo === null, 404);
                $woo->update(['keys' => ['key' => $key, 'secret' => $secret], 'state' => 'came', 'word_hash' => null, 'word_until' => null]);
            });
        });

        return response()->json(['status' => 'ok']);
    }

    /** News about an order: we ask there within a minute. Anything that is not signed with the secret of this shop changes nothing. */
    public function hear(Request $request, string $door, Tenant $tenant): JsonResponse
    {
        $shop = $this->shop('woo_door', $door);
        $text = (string) $request->getContent();
        abort_if(strlen($text) > self::MOST_BYTES, 413);

        $tenant->run($shop, function () use ($request, $text): void {
            $woo = WooShop::query()->firstOrFail();
            $sign = base64_encode(hash_hmac('sha256', $text, $woo->door_secret, true));
            abort_unless(hash_equals($sign, (string) $request->header('X-WC-Webhook-Signature')), 401);
            if ($woo->heard_at === null || $woo->heard_at->diffInSeconds(now()) > 60) {
                $woo->update(['heard_at' => now()]);
            }
            WooShop::query()->whereKey($woo->id)->where('state', 'on')->where('next_at', '>', DB::raw('now()'))->update(['next_at' => WooShop::now()]);
        });

        return response()->json(['status' => 'ok']);
    }

    private function shop(string $ask, string $name): Shop
    {
        abort_unless((bool) config('poshora.woo'), 404);
        $id = DB::scalar("select $ask(?)", [hash('sha256', $name)]);
        $shop = is_numeric($id) ? Shop::query()->whereKey((int) $id)->where('status', '<>', 'closed')->first() : null;
        abort_if($shop === null, 404);

        return $shop;
    }
}
