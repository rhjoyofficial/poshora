<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Tables that came together also go together. Each of their steps back asks first about
 * all of them, so that a "no" comes before anything is gone and not in the middle.
 */
final class OlderVersion
{
    public const COURIERS_SMS_ADS = [
        'parcels', 'courier_accounts', 'courier_messages', 'sent_messages', 'message_texts', 'no_messages', 'ad_accounts', 'ad_events',
    ];

    public const PROFIT = ['suppliers', 'purchases', 'supplier_moves', 'cost_entries', 'order_costs'];

    public const IMPORT_TEXTS = ['imports', 'import_rows', 'writings'];

    public const PAYOUTS = ['return_requests', 'return_checks', 'return_photos', 'payouts', 'payout_accepts', 'payout_columns'];

    public const DESIGNS = ['shop_pages', 'design_versions', 'design_turns', 'design_offers', 'credit_moves'];

    /** @param list<string> $tables */
    public static function refuseIfUsed(array $tables): void
    {
        $used = array_filter($tables, fn (string $table) => Schema::hasTable($table) && DB::table($table)->exists());

        if ($used !== []) {
            throw new RuntimeException('Shops already use '.implode(', ', $used).'. Go back with the code only and leave the tables: the older code does not mind them.');
        }
    }

    /** Tags, follow-ups and what was written on orders in the same version. */
    public static function refuseIfDaily(): void
    {
        self::refuseIfUsed(['tags', 'followups']);

        if (Schema::hasColumn('orders', 'phone2') && DB::table('orders')->whereRaw('num_nonnulls(mark, phone2) > 0')->exists()) {
            throw new RuntimeException('Orders have a second phone or a mark. Go back with the code only and leave the columns.');
        }
        if (Schema::hasColumn('variants', 'grams') && DB::table('variants')->whereNotNull('grams')->exists()) {
            throw new RuntimeException('Products have a weight. Go back with the code only and leave the columns.');
        }
    }

    /** Older code would show what lies in a bin as hidden, off or cancelled, and never empty it. */
    public static function refuseIfBinned(): void
    {
        foreach (['products', 'landing_pages', 'orders'] as $table) {
            if (Schema::hasColumn($table, 'binned_at') && DB::table($table)->whereNotNull('binned_at')->exists()) {
                throw new RuntimeException('Shops have things in their bin. Go back with the code only and leave the columns.');
            }
        }
    }

    /** Older code would count pieces that came back as sold. */
    public static function refuseIfPart(): void
    {
        if (Schema::hasColumn('orders', 'came_back') && DB::table('orders')->whereNotNull('came_back')->exists()) {
            throw new RuntimeException('Buyers have taken orders in part. Go back with the code only and leave the columns.');
        }
    }

    public static function refuseIfBarcodes(): void
    {
        if (Schema::hasColumn('variants', 'barcode') && DB::table('variants')->whereNotNull('barcode')->exists()) {
            throw new RuntimeException('Products have barcodes. Go back with the code only and leave the column.');
        }
    }

    /**
     * Kinds of site, details, bookings and news came together. Older code cannot draw the new parts of a design and
     * answers with an error, so here going back with the code only is no way out either.
     */
    public static function refuseIfSites(): void
    {
        $asks = [
            'bookings' => fn (): bool => DB::table('bookings')->exists(),
            'posts' => fn (): bool => DB::table('posts')->exists(),
            'bought_names' => fn (): bool => DB::table('bought_names')->exists(),
            'design_versions.design' => fn (): bool => DB::table('design_versions')->whereRaw("jsonb_path_exists(design, '$.sections[*] ? (@.kind == \"list\" || @.kind == \"form\" || @.kind == \"posts\")')")->exists(),
            'shop_fronts.site' => fn (): bool => DB::table('shop_fronts')->where('site', '<>', 'shop')->orWhere('sells', false)->exists(),
            'shop_fronts.motto' => fn (): bool => DB::table('shop_fronts')->whereRaw("num_nonnulls(motto, logo, map) > 0 or links <> '{}'")->exists(),
            'shop_fronts.sections' => fn (): bool => DB::table('shop_fronts')->whereRaw("jsonb_path_exists(sections, '$[*] ? (@.kind == \"list\" || @.kind == \"form\" || @.kind == \"posts\")')")->exists(),
        ];
        foreach ($asks as $place => $ask) {
            [$table, $column] = explode('.', $place) + [1 => 'id'];
            if (Schema::hasColumn($table, $column) && $ask()) {
                throw new RuntimeException("Shops already use $place. Older code cannot show what they have made with it, so do not go back: put the fault right in a new version.");
            }
        }
    }

    /** Everything of the daily tools came in one version, so each step back asks for all of it. */
    public static function refuseIfDailyTools(): void
    {
        self::refuseIfPart();
        self::refuseIfUsed(['help_messages', 'support_people', 'product_tags']);
        self::refuseIfBinned();
        self::refuseIfDaily();
    }

    /** Purchases, costs and what goods were worth came together. */
    public static function refuseIfProfit(): void
    {
        self::refuseIfUsed(self::PROFIT);
    }

    /** Imports, texts and what sellers said about their papers came together. */
    public static function refuseIfImported(): void
    {
        self::refuseIfUsed(self::IMPORT_TEXTS);

        if (Schema::hasColumn('products', 'papers') && DB::table('products')->whereRaw("papers <> '[]'")->exists()) {
            throw new RuntimeException('Sellers have said that they have papers. Go back with the code only and leave the column.');
        }
    }
}
