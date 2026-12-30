<?php

namespace App\Modules\Couriers\Outside;

/** Reads a list of places from an answer, and takes nothing else from it. */
final class Places
{
    /**
     * @param  list<string>  $names
     * @return list<array{id: string, name: string}>
     */
    public static function read(mixed $rows, string $id, array $names, int $most = 100): array
    {
        $found = [];
        foreach (is_array($rows) ? array_slice($rows, 0, 5000) : [] as $row) {
            $number = is_array($row) ? Line::sign($row[$id] ?? null) : null;
            if ($number === null) {
                continue;
            }
            $name = collect($names)->map(fn (string $key) => $row[$key] ?? null)->first(fn ($text) => is_string($text) && trim($text) !== '');
            $found[] = ['id' => $number, 'name' => mb_substr(trim((string) preg_replace('/[\p{C}\s]+/u', ' ', is_string($name) ? $name : $number)), 0, 80)];
            if (count($found) >= $most) {
                break;
            }
        }

        return $found;
    }
}
