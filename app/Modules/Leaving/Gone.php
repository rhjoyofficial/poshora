<?php

namespace App\Modules\Leaving;

use App\Modules\Shops\Models\Shop;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * The list of deleted shops. An old backup still holds them, and this list is no part of the database, so
 * server/restore.sh can delete them again. The time goes with the number, for after a restore numbers are given anew.
 */
final class Gone
{
    public static function add(Shop $shop): void
    {
        Storage::disk('local')->put(self::line($shop), '') ?: throw new RuntimeException('The list of deleted shops cannot be written.');
    }

    /** A shop that came back in the last moment must never be deleted by a restore. */
    public static function drop(Shop $shop): void
    {
        Storage::disk('local')->delete(self::line($shop)) ?: throw new RuntimeException('The list of deleted shops cannot be written.');
    }

    private static function line(Shop $shop): string
    {
        return "gone/$shop->id-".($shop->created_at?->getTimestamp() ?? 0);
    }
}
