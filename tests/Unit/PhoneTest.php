<?php

namespace Tests\Unit;

use App\Support\Phone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PhoneTest extends TestCase
{
    #[DataProvider('numbers')]
    public function test_numbers_become_one_shape(string $typed, ?string $kept): void
    {
        $this->assertSame($kept, Phone::normalise($typed));
    }

    /** @return array<string, array{string, string|null}> */
    public static function numbers(): array
    {
        return [
            'plain' => ['01712448093', '+8801712448093'],
            'with dash' => ['01712-448093', '+8801712448093'],
            'with country code' => ['+880 1712 448093', '+8801712448093'],
            'without plus' => ['8801712448093', '+8801712448093'],
            'Bangla digits' => ['০১৭১২৪৪৮০৯৩', '+8801712448093'],
            'too short' => ['0171244809', null],
            'unknown operator' => ['01212448093', null],
            'line break at the end' => ["01712448093\n1", null],
            'words' => ['hello', null],
            'empty' => ['', null],
        ];
    }
}
