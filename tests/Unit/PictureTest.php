<?php

namespace Tests\Unit;

use App\Modules\Shopfront\Picture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PictureTest extends TestCase
{
    /** On every phone the browser is asked for 1.4 dots of the photo for each dot of the layout, whatever is cut off. */
    #[DataProvider('photos')]
    public function test_every_phone_gets_the_same_sharpness(int $width, int $height, float $frame): void
    {
        $sizes = Picture::file('/a.webp', $width, $height)->sizes(26, 46, $frame);
        $drawn = 0.46 * max(1, $width / $height / $frame);

        foreach (['2.9dppx' => 3, '2.5dppx' => 2.625, '1.9dppx' => 2] as $rule => $dots) {
            preg_match("/\\(min-resolution: $rule\\) (\\d+)vw/", $sizes, $found);
            $this->assertEqualsWithDelta(1.4, (int) ($found[1] ?? 0) / 100 * $dots / $drawn, 0.06, $rule);
        }
    }

    /** @return array<string, array{int, int, float}> */
    public static function photos(): array
    {
        return ['tall' => [900, 1200, 0.8], 'square' => [1200, 1200, 0.8], 'wide' => [1200, 900, 0.8], 'very wide' => [1200, 675, 0.74], 'wide in a wide frame' => [1200, 900, 1.43]];
    }

    public function test_a_picture_that_is_not_cut_is_as_wide_as_its_place(): void
    {
        $sizes = Picture::file('/a.webp', 1200, 675)->sizes(22, 46, null);

        $this->assertStringStartsWith('(min-width: 48rem) 22vw, ', $sizes);
        $this->assertStringEndsWith(', 46vw', $sizes);
    }

    public function test_a_computer_can_have_another_frame(): void
    {
        $this->assertStringStartsWith('(min-width: 48rem) 58vw, ', Picture::file('/a.webp', 1200, 900)->sizes(35, 45, 0.74, 0.8));
    }
}
