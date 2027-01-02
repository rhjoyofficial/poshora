<?php

namespace App\Modules\Watching;

use App\Support\Counter;

/** Whether the companies we depend on still do their work for us. Counted in pieces of five minutes. */
final class Outside
{
    public const WHO = ['sms' => 'The SMS company', 'steadfast' => 'Steadfast', 'pathao' => 'Pathao', 'redx' => 'RedX'];

    private const PIECE = 300;

    /** So often it did not work, and more often than it did. One slow moment is none. */
    private const MANY = 5;

    public static function worked(string $who): void
    {
        Counter::hit(self::key($who, 'yes', 0), self::PIECE * 3);
    }

    public static function failed(string $who): void
    {
        Counter::hit(self::key($who, 'no', 0), self::PIECE * 3);
    }

    /** @return list<string> */
    public static function down(): array
    {
        $sum = fn (string $who, string $how): int => Counter::now(self::key($who, $how, 0)) + Counter::now(self::key($who, $how, 1));

        return array_values(array_filter(array_keys(self::WHO), fn (string $who) => $sum($who, 'no') >= self::MANY && $sum($who, 'no') > $sum($who, 'yes')));
    }

    private static function key(string $who, string $how, int $before): string
    {
        return "watch:outside:$who:$how:".(intdiv(now()->getTimestamp(), self::PIECE) - $before);
    }
}
