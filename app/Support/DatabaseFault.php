<?php

namespace App\Support;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use PDOException;
use Throwable;

/**
 * A database error quotes the row it is about: names, phones, addresses. The log
 * gets what is needed to find the fault, and none of that.
 */
final class DatabaseFault
{
    /** @return false|null false when this was one, so nothing else writes it down */
    public static function report(Throwable $e): ?bool
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof PDOException) {
                Log::error('Database error '.$cause->getCode(), self::about($cause));

                return false;
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    private static function about(PDOException $e): array
    {
        preg_match('/(?:constraint|relation|column|function) "?([a-z0-9_.]+)/', $e->getMessage(), $name);
        $ours = array_filter($e->getTrace(), fn (array $step) => str_starts_with($step['file'] ?? '', app_path()));

        return [
            'name' => $name[1] ?? null,
            // With question marks where the values were.
            'sql' => $e instanceof QueryException ? $e->getSql() : null,
            'at' => array_slice(array_values(array_map(fn (array $step) => substr($step['file'] ?? '', strlen(base_path()) + 1).':'.($step['line'] ?? 0), $ours)), 0, 5),
        ];
    }
}
