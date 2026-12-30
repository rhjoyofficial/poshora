<?php

namespace Tests\Unit;

use App\Modules\Design\Colour;
use PHPUnit\Framework\TestCase;

final class DesignColourTest extends TestCase
{
    /** The colours of the words, as in shop.css. */
    private const WORDS = ['loom' => ['#19203f', '#555b75'], 'orchard' => ['#17301f', '#4c6152'], 'reading' => ['#1c2226', '#566068']];

    public function test_every_colour_can_be_read_in_every_look(): void
    {
        foreach (self::WORDS as $look => $words) {
            foreach (range(0, 255, 17) as $red) {
                foreach (range(0, 255, 17) as $green) {
                    foreach (range(0, 255, 51) as $blue) {
                        $colour = Colour::on($look, sprintf('#%02x%02x%02x', $red, $green, $blue));
                        $this->assertGreaterThanOrEqual(4.5, Colour::contrast(Colour::parts($colour->hex), Colour::parts(Colour::PAGES[$look])));
                        foreach ($words as $word) {
                            $this->assertGreaterThanOrEqual(4.5, Colour::contrast(Colour::parts($word), Colour::parts($colour->soft)), "$look $colour->soft $word");
                        }
                    }
                }
            }
        }
    }

    public function test_a_colour_that_reads_well_stays_as_it_is(): void
    {
        $this->assertFalse(Colour::on('loom', '#25357f')->changed);
        $this->assertSame('#25357f', Colour::on('loom', '#25357f')->hex);
        $this->assertTrue(Colour::on('loom', '#ffd400')->changed);
    }

    public function test_only_a_colour_is_a_colour(): void
    {
        foreach (['red', '#fff', '#12345g', '#123456;}body{', "#123456\n", '#ABCDEF', null, 5, []] as $wrong) {
            $this->assertFalse(Colour::isOne($wrong));
        }
    }

    public function test_the_grounds_are_the_ones_of_the_style_sheet(): void
    {
        $css = (string) file_get_contents(__DIR__.'/../../resources/css/shop.css');
        preg_match_all('/--color-page: (#[0-9a-f]{6})/', $css, $found);
        $this->assertSame(array_values(Colour::PAGES), $found[1]);
        foreach (array_merge(...array_values(self::WORDS)) as $word) {
            $this->assertStringContainsString($word, $css);
        }
    }
}
