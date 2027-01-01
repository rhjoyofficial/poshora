<?php

namespace App\Modules\Payments\Http;

use App\Http\Controllers\Controller;
use App\Modules\Payments\Actions\PhoneCode;
use App\Modules\Payments\Jobs\MatchText;
use App\Modules\Payments\Jobs\TellOfPhone;
use App\Modules\Payments\Models\PayNumber;
use App\Modules\Payments\Models\PayPhone;
use App\Modules\Payments\Models\PayText;
use App\Modules\Payments\Trx;
use App\Modules\Shops\Models\Shop;
use App\Support\Audit\AuditLog;
use App\Support\Counter;
use App\Support\Network;
use App\Support\Tenancy\Tenant;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Where the phone of a shop tells which money came. Its key can do this one thing
 * and read nothing: every answer is the same, whether an order was found or not.
 */
final class PhoneDoorController extends Controller
{
    public const MOST_BYTES = 32768;

    private const MOST_AT_ONCE = 50;

    private const MOST_A_DAY = 3000;

    /** So many wrong keys in a minute from one place. A right key is never held up by them. */
    private const WRONG_KEYS = 300;

    /** A phone may have been off for a while. What is older belongs to nothing that is still open. */
    private const DAYS_BACK = 14;

    public function __construct(private readonly Tenant $tenant) {}

    public function join(Request $request, AuditLog $audit): JsonResponse
    {
        $body = $this->body($request);
        [$code, $name] = [$body['code'] ?? null, $body['name'] ?? null];
        $name = is_string($name) ? mb_substr(trim((string) preg_replace('/[^\p{L}\p{M}\p{N} ._()-]+/u', '', $name)), 0, 60) : '';
        $key = bin2hex(random_bytes(32));
        $found = is_string($code) && strlen($code) <= 20
            ? DB::selectOne('select * from join_pay_phone(?, ?, ?)', [PhoneCode::hash($code), hash('sha256', $key), $name === '' ? 'Android' : $name]) : null;
        abort_if($found !== null && (int) $found->id === 0, 409);
        $shop = $found === null ? null : Shop::query()->whereKey((int) $found->shop_id)->first();
        abort_if($shop === null, 422);

        $this->tenant->run($shop, fn () => $audit->write('pay.phone_added', PayPhone::query()->findOrFail((int) $found->id), null, ['name' => $name]));
        TellOfPhone::dispatch($shop->id);

        return response()->json(['key' => $key, 'shop' => $shop->name]);
    }

    /** Also sent without any text now and then, so the shop sees that the phone is alive. */
    public function hear(Request $request): JsonResponse
    {
        $body = $this->body($request);

        return $this->phone($request, function (PayPhone $phone, Shop $shop) use ($body): JsonResponse {
            $texts = is_array($body['texts'] ?? null) ? array_values($body['texts']) : [];
            // To say yes to what was not read would be to lose it.
            abort_if(count($texts) > self::MOST_AT_ONCE, 422);
            foreach (array_filter(array_map(self::read(...), $texts)) as $text) {
                // The same message again changes nothing, and neither does another sum under the same number.
                if (PayText::query()->where('how', $text['how'])->whereRaw('trx_key = trx_key(?)', [$text['trx']])->exists()) {
                    continue;
                }
                abort_if(Counter::hit("pay-phone $phone->id", 86400) > self::MOST_A_DAY, 429);
                $isNew = PayText::query()->insertOrIgnore(['shop_id' => $shop->id, 'phone_id' => $phone->id] + $text) === 1;
                $isNew && MatchText::dispatch($shop->id, $text['how'], $text['trx']);
            }

            $strange = $body['strange'] ?? null;
            $strange = in_array($strange, PayNumber::WAYS, true) ? ['strange_at' => now(), 'strange_how' => $strange] : [];
            $reads = is_bool($body['reads'] ?? null) ? $body['reads'] : $phone->reads;
            if ($strange !== [] || $reads !== $phone->reads || $phone->heard_at === null || $phone->heard_at->diffInSeconds(now()) > 60) {
                $phone->update(['heard_at' => now(), 'reads' => $reads] + $strange);
            }

            // What could not be read will not be better the next time, so the phone lets go of it as well.
            return response()->json(['status' => 'ok']);
        });
    }

    public function leave(Request $request, PhoneCode $phones): JsonResponse
    {
        // Leaving is possible at any time, also when the door is shut.
        return $this->phone($request, function (PayPhone $phone) use ($phones): JsonResponse {
            $phones->off($phone->id);

            return response()->json(['status' => 'ok']);
        });
    }

    /** @param Closure(PayPhone, Shop): JsonResponse $work */
    private function phone(Request $request, Closure $work): JsonResponse
    {
        $key = (string) $request->bearerToken();
        $found = preg_match('/^[0-9a-f]{64}$/D', $key) === 1 ? DB::selectOne('select * from pay_phone(?)', [hash('sha256', $key)]) : null;
        $shop = $found === null ? null : Shop::query()->whereKey((int) $found->shop_id)->where('status', '<>', 'closed')->first();
        if ($shop === null) {
            abort(Counter::hit('pay-phone wrong '.Network::of((string) $request->ip()), 60) > self::WRONG_KEYS ? 429 : 401);
        }

        return $this->tenant->run($shop, fn () => $work(PayPhone::query()->findOrFail((int) $found->id), $shop));
    }

    /** @return array<mixed> */
    private function body(Request $request): array
    {
        abort_unless((bool) config('poshora.pay_phones.on'), 404);
        $text = (string) $request->getContent();
        abort_if(strlen($text) > self::MOST_BYTES, 413);
        $body = json_decode($text, true, 5);
        abort_unless(is_array($body), 400);

        return $body;
    }

    /** @return array{how: string, trx: string, came: int, sender_end: string|null, sent_at: Carbon}|null */
    private static function read(mixed $text): ?array
    {
        if (! is_array($text)) {
            return null;
        }
        [$how, $trx, $came, $end, $at, $ago] = [$text['how'] ?? null, $text['trx'] ?? null, $text['came'] ?? null, $text['end'] ?? null, $text['at'] ?? null, $text['ago'] ?? null];
        if (! is_string($how) || ! in_array($how, PayNumber::WAYS, true) || ! is_string($trx) || strlen($trx) > 40
            || ! is_int($came) || $came < 100 || $came > 100_000_000_00 || ! is_int($at)
            || ($end !== null && (! is_string($end) || preg_match('/^\d{3,4}$/D', $end) !== 1))) {
            return null;
        }
        $trx = Trx::read($how, $trx);

        return $trx === null ? null : ['how' => $how, 'trx' => $trx, 'came' => $came, 'sender_end' => $end, 'sent_at' => self::when($at, is_int($ago) ? $ago : null)];
    }

    /**
     * When the money came. The message has the time of the network, and the phone says how long ago it got it; the clock
     * of the phone itself may be wrong by years. Where neither can be true the line counts as old, so a person looks at it.
     */
    private static function when(int $network, ?int $ago): Carbon
    {
        $now = now()->getTimestamp();
        $oldest = $now - self::DAYS_BACK * 86400;
        $got = $ago !== null && $ago >= 0 && $ago <= self::DAYS_BACK * 86400 ? $now - $ago : null;

        return Carbon::createFromTimestamp(match (true) {
            $network <= $now + 600 && $network >= ($got === null ? $oldest : $got - 3 * 86400) => $network,
            default => $got ?? $oldest,
        });
    }
}
