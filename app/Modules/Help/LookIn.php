<?php

namespace App\Modules\Help;

use App\Modules\Accounts\Models\User;
use App\Modules\Accounts\SecondStep;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use App\Support\Audit\AuditLog;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use IntlChar;
use Symfony\Component\HttpFoundation\Response;

/**
 * One of us looks into a shop, because its owner said so. The database refuses
 * every change meanwhile, and the shop sees which pages were opened.
 */
final class LookIn
{
    /** Pages with these names and no others. Not here: the inbox, keys, files to take away, staff, and what the shop pays. */
    public const PAGES = [
        'today', 'orders', 'orders.show', 'orders.later', 'orders.payments', 'orders.unfinished', 'payouts', 'payouts.owed', 'payouts.show',
        'returns', 'returns.show', 'couriers', 'purchases', 'purchases.show', 'suppliers', 'suppliers.show',
        'accounts', 'accounts.products', 'accounts.costs', 'accounts.ads', 'accounts.missing', 'customers', 'customers.show',
        'look', 'pictures', 'posters', 'posters.photo', 'posters.logo', 'posts', 'posts.edit', 'details', 'look.frame', 'preview', 'settings', 'daily', 'sms', 'sms.texts', 'offers', 'coupons.edit', 'landing.edit',
        'products', 'products.edit', 'imports', 'stock', 'stock.show', 'sheets', 'sheets.show', 'sheets.review', 'reviews', 'reviews.photo', 'bin', 'woo', 'woo.goods',
    ];

    /** What buyers see as well, or will see. Nothing in it is hidden. */
    private const AS_BUYERS_SEE = ['look.frame', 'preview', 'reviews.photo'];

    /** So long an address may be. The shop reads all of it, so nothing can stand behind the end of what is kept. */
    private const LONGEST = 2000;

    /**
     * What people write between the digits of a number: any run of signs, also as it stands in a link.
     * In "%20" the two digits may belong to the sign or to the number, so both are tried, and a few signs of both kinds mixed.
     */
    private const GAPS = ['(?:%[0-9A-Fa-f]{2}|[^\p{L}\p{N}])*+', '[^\p{L}\p{N}]*+', '(?:%[0-9A-Fa-f]{2}|[^\p{L}\p{N}]){0,3}'];

    private const DAYS = '(?<!\d)(?:(?:19|20)\d\d-[01]\d-[0-3]\d(?:[T ]\d\d:\d\d(?::\d\d(?:\.\d+)?)?(?: ?(?:[+-]\d\d(?::?\d\d)?|Z))?)?|\d{1,2}[\/.-]\d{1,2}[\/.-](?:19|20)\d\d)(?!\d)';

    private const DATA = '~(<script data-page="[^"]*" type="application/json">)(.*?)(</script>)~s';

    public function __construct(private readonly SecondStep $second, private readonly AuditLog $audit) {}

    /** Whether the page that is being made now is for one of us. Then nothing may be found by a mobile number: digit by digit it would come out. */
    public static function runs(): bool
    {
        return request()->attributes->has('look');
    }

    /**
     * What a name, a bill or a code is compared with. While one of us looks, words with a digit in them find
     * only what is the same from end to end. A number that somebody typed into a name would come out piece by piece.
     */
    public static function like(string $search): string
    {
        $safe = addcslashes($search, '%_\\');

        return self::runs() && preg_match('/\p{N}/u', $search) !== 0 ? $safe : "%$safe%";
    }

    /** Null for everybody who is not one of us, for us while the owner has not said yes, and in a closed shop. */
    public function allowed(mixed $user, Shop $shop): ?SupportLook
    {
        return $shop->status !== 'closed' && $user instanceof User && DB::scalar('select is_support()') === true && $this->second->isOn($user) ? SupportLook::current() : null;
    }

    public function pass(Request $request, Shop $shop, User $user, SupportLook $look, Closure $next): Response
    {
        if (! $request->isMethodSafe()) {
            abort_unless($request->inertia(), 403);

            return back(303)->with('note', __('help.only_look'));
        }
        $name = $request->route()?->getName();
        abort_unless(in_array($name, self::PAGES, true), 403);

        $member = (new Member)->forceFill(['shop_id' => $shop->id, 'user_id' => $user->id, 'phone' => $user->phone, 'name' => $user->name, 'role' => Role::Support, 'status' => 'active']);
        $member->setRelation('adjustments', new Collection);
        $request->attributes->set('shop', $shop);
        $request->attributes->set('member', $member);
        $request->attributes->set('look', $look);
        $this->note($request, $look, (string) $name);

        $level = DB::transactionLevel();
        DB::beginTransaction();
        try {
            DB::statement('set transaction read only');
            $response = $next($request);
        } finally {
            DB::rollBack($level);
        }

        return in_array($name, self::AS_BUYERS_SEE, true) || $response->getStatusCode() >= 300 ? $response : self::masked($response);
    }

    /** A page that asks again by itself is one line for each minute. */
    private function note(Request $request, SupportLook $look, string $name): void
    {
        // Put together from the page that really opens. What was typed as the address can be written in many ways.
        $where = $request->route()?->originalParameters() ?? [];
        $asked = $request->query->all();
        ksort($asked);
        $full = Str::after(route($name, $where, false), '/s/'.($where['shop'] ?? '')).($asked === [] ? '' : '?'.http_build_query($asked));
        abort_if(strlen($full) > self::LONGEST, 414);
        $sign = hash('sha256', "$name $full");
        $last = DB::table('audit_entries')->where('action', 'support.looked')->orderByDesc('id')->first(['subject_id', 'user_id', 'after', 'created_at']);
        $was = $last === null ? null : json_decode((string) $last->after, true);
        if ($last !== null && $last->subject_id === $look->id && $last->user_id === $request->user()?->getAuthIdentifier() && is_array($was) && ($was['sign'] ?? null) === $sign && now()->subMinute()->lt($last->created_at)) {
            return;
        }
        $this->audit->write('support.looked', $look, null, ['page' => $full, 'name' => $name, 'sign' => $sign]);
    }

    /** What we cannot read we do not show. */
    private static function masked(Response $response): Response
    {
        if ($response instanceof JsonResponse && $response->headers->has('X-Inertia')) {
            return $response->setData(self::page($response->getData()));
        }

        $found = 0;
        $html = preg_replace_callback(self::DATA, fn (array $part) => $part[1].json_encode(self::page(json_decode($part[2], flags: JSON_THROW_ON_ERROR)), JSON_HEX_TAG | JSON_THROW_ON_ERROR).$part[3], (string) $response->getContent(), -1, $found);
        abort_unless($found === 1 && is_string($html), 403);

        return $response->setContent($html);
    }

    private static function page(mixed $page): mixed
    {
        if (! is_object($page) || ! isset($page->props) || ! is_object($page->props)) {
            abort(403);
        }
        foreach (get_object_vars($page->props) as $key => $value) {
            // Our own words have a sample number in them.
            $page->props->$key = $key === 'texts' ? $value : self::hide($value);
        }

        return $page;
    }

    private static function hide(mixed $value): mixed
    {
        if (is_string($value)) {
            return self::text($value);
        }
        if (is_array($value)) {
            return array_map(self::hide(...), $value);
        }
        if (is_object($value)) {
            foreach (get_object_vars($value) as $key => $inner) {
                $value->$key = self::hide($inner);
            }
        }

        return $value;
    }

    /** A phone number keeps its last two digits, so both sides can say which one they mean. A buyer's own page opens with its address alone. */
    public static function text(string $text): string
    {
        $text = preg_replace('~/o/[A-Za-z0-9]{32}~', '/o/', $text) ?? '';
        $digits = preg_match_all('/\p{Nd}/u', $text);
        if ($digits === false) {
            return '';
        }
        if ($digits < 8) {
            return $text;
        }

        // The same text with the digits of every script as ours, sign for sign.
        $plain = (string) preg_replace_callback('/[^\x00-\x7F]/u', fn (array $sign) => ($digit = IntlChar::charDigitValue($sign[0])) < 0 ? $sign[0] : (string) $digit, $text);
        if (preg_match_all(self::numbers(), $plain, $found, PREG_OFFSET_CAPTURE) === false) {
            return '';
        }
        foreach (array_reverse($found[0]) as [$number, $at]) {
            [$at, $long] = [mb_strlen(substr($plain, 0, $at)), mb_strlen($number)];
            preg_match_all('/\p{Nd}/u', mb_substr($text, $at, $long), $signs);
            $mobile = preg_match('/^(?:(?:00)?88)?0?1[3-9]/', (string) preg_replace('/[^0-9]/', '', $number)) === 1;
            $text = mb_substr($text, 0, $at).($mobile ? '01' : '').'*******'.implode('', array_slice($signs[0], -2)).mb_substr($text, $at + $long);
        }

        return $text;
    }

    /** Days are left alone. After them: our mobile numbers, longer ones that begin like it, numbers from abroad, and lines on a desk. */
    private static function numbers(): string
    {
        $line = '[\s.()\/-]{0,2}';
        $each = fn (string $form): string => implode('', array_map(fn (string $gap) => '|'.str_replace('GAP', $gap, $form), self::GAPS));

        return '~'.self::DAYS.'(*SKIP)(*FAIL)'
            .$each('(?<!\d)(?:(?:(?:\+|00)GAP)?88GAP)?(?:0GAP)?1GAP[3-9](?:GAP\d){8}(?!\d)')
            .'|(?<!\d)(?:88)?01[3-9]\d{8,}'
            .$each('(?:\+|(?<!\d)00)GAP[1-9](?:GAP\d){7,13}(?!\d)')
            .$each('(?<!\d)(?:971GAP5(?:GAP\d){8}|91GAP[6-9](?:GAP\d){9})(?!\d)')
            ."|(?<!\\d)0{$line}[2-9](?:$line\\d){6,9}(?!\\d)~u";
    }
}
