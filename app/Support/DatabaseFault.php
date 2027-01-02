<?php

namespace App\Support;

use GuzzleHttp\Exception\TransferException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;
use PDOException;
use Throwable;

/**
 * A database error quotes the row it is about: names, phones, addresses. The log
 * gets what is needed to find the fault, and none of that. The same for what another
 * company answered, and for its address: some of them want our key in there.
 */
final class DatabaseFault
{
    /** Not null, foreign key, unique, check, exclusion; no such column, table, function. */
    private const NAMES_ONLY = ['23502', '23503', '23505', '23514', '23P01', '42703', '42P01', '42883'];

    /** @return false|null false when this was one, so nothing else writes it down */
    public static function report(Throwable $e): ?bool
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof PDOException) {
                Log::error('Database error '.$cause->getCode(), self::about($cause));

                return false;
            }
            if ($cause instanceof HttpClientException || $cause instanceof TransferException) {
                Log::error('Another company could not be asked', ['fault' => $cause::class, 'status' => $cause instanceof RequestException ? $cause->response->status() : null, 'at' => self::ours($cause)]);

                return false;
            }
        }

        return null;
    }

    /** For the list of broken jobs: where it broke. In words only if they are our own. */
    public static function told(Throwable $e): string
    {
        $lines = [];
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            $words = match (true) {
                $cause instanceof PDOException => $cause->getCode().' '.self::name($cause),
                str_starts_with($cause->getFile(), app_path()) => $cause->getMessage(),
                default => '',
            };
            $lines[] = trim($cause::class.' '.$words).' at '.substr($cause->getFile(), strlen(base_path()) + 1).':'.$cause->getLine().' '.implode(' ', self::ours($cause));
        }

        return implode("\n", $lines);
    }

    /** @return list<string> the steps in our own code */
    private static function ours(Throwable $e): array
    {
        $ours = array_filter($e->getTrace(), fn (array $step) => str_starts_with($step['file'] ?? '', app_path()));

        return array_slice(array_values(array_map(fn (array $step) => substr($step['file'] ?? '', strlen(base_path()) + 1).':'.($step['line'] ?? 0), $ours)), 0, 5);
    }

    /** @return array<string, mixed> */
    private static function about(PDOException $e): array
    {
        return [
            'name' => self::name($e),
            // With question marks where the values were.
            'sql' => $e instanceof QueryException ? $e->getSql() : null,
            'at' => self::ours($e),
        ];
    }

    /**
     * The broken rule, or the table or column that is not there. Only these errors name
     * nothing but parts of the database; others quote what somebody typed.
     */
    private static function name(PDOException $e): ?string
    {
        [$code, , $said] = ($e->errorInfo ?? []) + [null, null, null];

        if (! is_string($said) || ! in_array($code, self::NAMES_ONLY, true)) {
            return null;
        }
        // The lines after the first quote the row.
        $first = strtok($said, "\n") ?: '';

        foreach (['constraint', 'column', 'relation', 'function'] as $kind) {
            if (preg_match("/\\b$kind \"?([a-z0-9_.]+)/", $first, $found) === 1) {
                return $found[1];
            }
        }

        return null;
    }
}
