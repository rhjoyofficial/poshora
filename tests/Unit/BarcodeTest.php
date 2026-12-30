<?php

namespace Tests\Unit;

use App\Support\Barcode;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class BarcodeTest extends TestCase
{
    public function test_the_signs_and_the_check_sign(): void
    {
        // 105 starts pairs of digits, 100 changes to single signs, 106 ends. The one before it is the check.
        $this->assertSame([105, 10, 1, 14, 106], Barcode::codes('1001'));
        $this->assertSame([105, 10, 0, 100, 17, 71, 106], Barcode::codes('10001'));
        $this->assertSame([104, 23, 24, 106], Barcode::codes('7'));
    }

    public function test_the_drawing_is_as_wide_as_its_signs(): void
    {
        // Four signs of 11 units, the last one of 13, ten empty units on both sides.
        $this->assertStringContainsString('viewBox="0 0 77 40"', Barcode::svg('1001'));
    }

    public function test_only_digits(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Barcode::codes('10"/>');
    }
}
