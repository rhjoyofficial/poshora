<?php

namespace App\Modules\Shops\Actions;

use App\Modules\Shops\Models\Shop;
use Illuminate\Support\Str;

/** Three free addresses made from the shop name. */
final class SuggestAddresses
{
    /** Names that would confuse buyers or that we need ourselves. */
    public const RESERVED = [
        'www', 'app', 'api', 'admin', 'mail', 'help', 'support', 'status', 'blog', 'cdn', 'static', 'assets',
        'poshora', 'account', 'login', 'signin', 'pay', 'payment', 'billing', 'bkash', 'nagad', 'rocket', 'security',
        'dev', 'test', 'staging', 'ftp', 'smtp', 'ns1', 'ns2', 'shop', 'store', 'sign-in', 'log-in', 'signup', 'sign-up', 'verify',
        'customer-care', 'payments', 'accounts', 'webmail', 'autodiscover', 'autoconfig', 'postmaster', 'mta-sts',
    ];

    /** Nobody gets an address that sounds like us or like a company that holds money: poshora-login, bkash-payment. */
    private const NOT_THEIRS = ['poshora', 'bkash', 'nagad', 'rocket', 'upay'];

    /** @return list<string> */
    public function __invoke(string $name): array
    {
        $base = trim(Str::limit(implode('-', array_diff(explode('-', Str::slug($name)), self::NOT_THEIRS)), 28, ''), '-');

        if (strlen($base) < 3) {
            $base = 'dokan-'.Str::lower(Str::random(5));
        }

        $ideas = [$base, "$base-bd", "$base-shop", "my-$base", "$base-online", "$base-store"];

        for ($i = 0; $i < 4; $i++) {
            $ideas[] = $base.'-'.random_int(100, 999);
        }

        $ideas = array_values(array_unique(array_filter($ideas, self::isAllowed(...))));
        $taken = Shop::query()->whereIn('slug', $ideas)->pluck('slug')->all();

        return array_slice(array_values(array_diff($ideas, $taken)), 0, 3);
    }

    public static function isAllowed(string $slug): bool
    {
        return preg_match('/^[a-z0-9][a-z0-9-]{1,38}[a-z0-9]$/D', $slug) === 1
            && ! in_array($slug, self::RESERVED, true)
            && array_intersect(explode('-', $slug), self::NOT_THEIRS) === []
            // Own domains point to names under this one.
            && $slug !== Str::before((string) config('poshora.domains.target'), '.')
            && ! str_starts_with($slug, 'xn--');
    }
}
