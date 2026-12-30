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

    /** @param list<string> $tables */
    public static function refuseIfUsed(array $tables): void
    {
        $used = array_filter($tables, fn (string $table) => Schema::hasTable($table) && DB::table($table)->exists());

        if ($used !== []) {
            throw new RuntimeException('Shops already use '.implode(', ', $used).'. Go back with the code only and leave the tables: the older code does not mind them.');
        }
    }
}
