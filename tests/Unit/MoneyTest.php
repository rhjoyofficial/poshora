<?php

namespace Tests\Unit;

use App\Support\Money;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MoneyTest extends TestCase
{
    /** @return list<array{string, int|null}> */
    public static function typed(): array
    {
        return [
            ['1850', 185000], ['1,850', 185000], ['1,78,559.61', 17855961], ['৩,৭০০.৫', 370050], ['0', 0], [' 12 ', 1200],
            ["\u{09F3}480", 48000], ['100000000', 10_000_000_000], ['999999999', 99_999_999_900],
            ['', null], ['-1', null], ['1e5', null], ['1850.555', null], ['12.', null], ['.5', null], ['0x10', null],
            ['1000000001', null], ['1850 taka', null], ["1850\n", null], ['NaN', null],
        ];
    }

    #[DataProvider('typed')]
    public function test_it_reads_what_people_type(string $typed, ?int $poisha): void
    {
        $this->assertSame($poisha, Money::read($typed));
    }
}
