<?php

namespace Tests\Unit;

use App\Modules\Messages\Parts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PartsTest extends TestCase
{
    #[DataProvider('texts')]
    public function test_parts_are_counted_as_the_networks_do(string $text, int $signs, int $parts): void
    {
        $size = Parts::of($text);

        $this->assertSame([$signs, $parts], [$size->signs, $size->parts]);
    }

    /** @return array<string, array{string, int, int}> */
    public static function texts(): array
    {
        return [
            'nothing' => ['', 0, 1],
            'plain, one full' => [str_repeat('a', 160), 160, 1],
            'plain, one too many' => [str_repeat('a', 161), 161, 2],
            'plain, two full' => [str_repeat('a', 306), 306, 2],
            'plain, three' => [str_repeat('a', 307), 307, 3],
            'digits are plain' => [str_repeat('7', 160), 160, 1],
            'brackets take two' => [str_repeat('[', 80), 160, 1],
            'brackets, one too many' => [str_repeat('[', 81), 162, 2],
            // 76 brackets fill 152 of 153: the next one does not fit in the last place.
            'a bracket is not cut in half' => [str_repeat('[', 153), 306, 3],
            'bangla, one full' => [str_repeat("\u{0995}", 70), 70, 1],
            'bangla, one too many' => [str_repeat("\u{0995}", 71), 71, 2],
            'bangla, two full' => [str_repeat("\u{0995}", 134), 134, 2],
            'bangla, three' => [str_repeat("\u{0995}", 135), 135, 3],
            'one bangla letter in a plain text' => [str_repeat('a', 70)."\u{0995}", 71, 2],
            'a curly quote is not plain' => [str_repeat('a', 70)."\u{2019}", 71, 2],
            'a face takes two' => [str_repeat("\u{1F600}", 35), 70, 1],
            'a face is not cut in half' => [str_repeat("\u{1F600}", 67), 134, 3],
        ];
    }
}
