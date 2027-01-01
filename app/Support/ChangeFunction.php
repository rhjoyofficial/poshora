<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/** For migrations: a function of an earlier step gets one more case. */
final class ChangeFunction
{
    /** Puts one piece in the place of another. It stops when the function is not the one that the step knows. */
    public static function text(string $function, string $from, string $to): void
    {
        self::texts($function, [[$from, $to]]);
    }

    /**
     * Several pieces at once. One after the other, the function would not be whole in between.
     *
     * @param  list<array{string, string}>  $changes
     */
    public static function texts(string $function, array $changes): void
    {
        $now = (string) DB::scalar("select pg_get_functiondef('$function'::regprocedure)");
        foreach ($changes as [$from, $to]) {
            if (substr_count($now, $from) !== 1) {
                throw new RuntimeException("$function is not the one that this step knows.");
            }
            $now = str_replace($from, $to, $now);
        }
        DB::connection()->getPdo()->exec($now);
    }
}
