<?php

namespace App\Modules\Watching;

/** What server/backup.sh has written down. A backup that stopped makes no noise by itself. */
final class Backups
{
    private const MINUTE = 60;

    private const DAY = 86400;

    /** @return list<Fault> */
    public static function late(): array
    {
        $folder = (string) config('poshora.watch.backup');
        if ($folder === '') {
            return [];
        }
        $faults = [];
        foreach ([
            'copied' => [15 * self::MINUTE, 'The copy outside is not fresh', true],
            'base' => [30 * 3600, 'There was no base backup last night', false],
            'cleaned' => [3 * self::DAY, 'The copy outside was not checked and old things in it stay', false],
            'practiced' => [35 * self::DAY, 'Bringing the backup back was not practised this month', false],
        ] as $name => [$most, $said, $urgent]) {
            // On a new server the time runs from its first minute.
            $since = self::time("$folder/$name") ?? self::time("$folder/begun") ?? 0;
            if (time() - $since > $most) {
                $faults[] = new Fault("backup.$name", $said, $urgent);
            }
        }

        return $faults;
    }

    private static function time(string $file): ?int
    {
        $text = is_file($file) ? trim((string) @file_get_contents($file)) : '';

        return ctype_digit($text) ? (int) $text : null;
    }
}
