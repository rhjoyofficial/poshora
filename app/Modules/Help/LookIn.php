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
        'look', 'look.frame', 'preview', 'settings', 'daily', 'sms', 'sms.texts', 'offers', 'coupons.edit', 'landing.edit',
        'products', 'products.edit', 'imports', 'stock', 'stock.show', 'sheets', 'sheets.show', 'sheets.review', 'reviews', 'reviews.photo', 'bin',
    ];

    /** What buyers see as well, or will see. Nothing in it is hidden. */
    private const AS_BUYERS_SEE = ['look.frame', 'preview', 'reviews.photo'];

    private const DATA = '~(<script data-page="[^"]*" type="application/json">)(.*?)(</script>)~s';

    public function __construct(private readonly SecondStep $second, private readonly AuditLog $audit) {}

    /** Whether the page that is being made now is for one of us. Then nothing may be found by a mobile number: digit by digit it would come out. */
    public static function runs(): bool
    {
        return request()->attributes->has('look');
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
        $sign = hash('sha256', "$name $full");
        $last = DB::table('audit_entries')->where('action', 'support.looked')->orderByDesc('id')->first(['subject_id', 'after', 'created_at']);
        $was = $last === null ? null : json_decode((string) $last->after, true);
        if ($last !== null && $last->subject_id === $look->id && is_array($was) && ($was['sign'] ?? null) === $sign && now()->subMinute()->lt($last->created_at)) {
            return;
        }
        $this->audit->write('support.looked', $look, null, ['page' => Str::limit($full, 200, ''), 'name' => $name, 'sign' => $sign]);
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

    /** A mobile number keeps its last two digits, so both sides can say which one they mean. A buyer's own page opens with its address alone. */
    public static function text(string $text): string
    {
        $text = preg_replace('~/o/[A-Za-z0-9]{32}~', '/o/', $text) ?? '';

        return preg_replace_callback(
            '/(?<![0-9০-৯])(?:(?:\+|00|০০)?[8৮][8৮][\s.()-]*)?(?:[0০][\s.()-]*)?[1১][\s.()-]*[3-9৩-৯](?:[\s.()-]*[0-9০-৯]){8}(?![0-9০-৯])/u',
            fn (array $number) => '01*******'.mb_substr($number[0], -2), $text,
        ) ?? '';
    }
}
