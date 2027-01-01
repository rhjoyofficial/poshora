<?php

namespace App\Modules\Woo\Actions;

use App\Modules\Shops\Models\Shop;
use App\Modules\Woo\Models\WooShop;
use App\Support\Audit\AuditLog;
use App\Support\StrangerSite;
use Illuminate\Support\Facades\DB;

/** Sends the seller to the own WooCommerce shop, where they say yes. No key is typed or shown. */
final class JoinWoo
{
    private const MINUTES = 30;

    public function __construct(private readonly AuditLog $audit) {}

    /** What was typed as the address of the shop, or null if it cannot be one. Always the secret way. */
    public static function address(string $typed): ?string
    {
        $clean = StrangerSite::clean($typed);
        if ($clean === null) {
            return null;
        }
        $clean = rtrim((string) preg_replace(['#^http://#', '#[?].*$#', '#/wp-(admin|login\.php).*$#'], ['https://', '', ''], $clean), '/');

        return strlen($clean) > 300 ? null : $clean;
    }

    /** @return string|null the page to go to, or null when a shop is joined already */
    public function __invoke(Shop $shop, string $address): ?string
    {
        $word = bin2hex(random_bytes(32));
        $back = bin2hex(random_bytes(32));
        $door = bin2hex(random_bytes(20));
        $asked = DB::transaction(function () use ($shop, $address, $word, $back, $door): bool {
            Shop::query()->whereKey($shop->id)->lockForUpdate()->firstOrFail();
            $there = WooShop::mine();
            if ($there !== null && in_array($there->state, ['checks', 'on'], true)) {
                return false;
            }
            // Joined once more after a stop: what was made there in between is still to come.
            $kept = $there?->address === $address ? $there->only(['first_after', 'read_until', 'read_mark', 'stock_on']) : [];
            $there?->delete();
            $joined = WooShop::query()->create([
                ...$kept,
                'address' => $address, 'state' => 'asked', 'word_hash' => hash('sha256', $word), 'word_until' => now()->addMinutes(self::MINUTES),
                'back_hash' => hash('sha256', $back), 'back_until' => now()->addMinutes(self::MINUTES), 'door' => $door, 'door_hash' => hash('sha256', $door), 'door_secret' => bin2hex(random_bytes(20)),
            ]);
            $this->audit->write('woo.asked', $joined, null, ['address' => $address]);

            return true;
        });

        return ! $asked ? null : "$address/wc-auth/v1/authorize?".http_build_query([
            'app_name' => config('poshora.company.name'), 'scope' => 'read_write', 'user_id' => (string) $shop->id,
            'return_url' => route('woo.back', ['word' => $back]), 'callback_url' => route('woo.keys', ['word' => $word]),
        ]);
    }
}
