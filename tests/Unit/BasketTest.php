<?php

namespace Tests\Unit;

use App\Modules\Orders\Basket;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BasketTest extends TestCase
{
    public function test_it_reads_back_what_it_wrote(): void
    {
        $basket = Basket::of([12 => 2, 15 => 1]);

        $this->assertSame('12.2-15.1', $basket->write());
        $this->assertSame([12 => 2, 15 => 1], Basket::read('12.2-15.1')->lines);
        $this->assertSame(3, $basket->pieces());
    }

    #[DataProvider('nonsense')]
    public function test_nonsense_becomes_an_empty_basket(mixed $text): void
    {
        $this->assertTrue(Basket::read($text)->isEmpty());
    }

    /** @return array<string, array{mixed}> */
    public static function nonsense(): array
    {
        return [
            'nothing' => [null], 'a list' => [['12' => '1']], 'words' => ['abc'], 'no count' => ['12'], 'zero' => ['12.0'],
            'minus' => ['12.-1'], 'part of a piece' => ['12.1.5'], 'id zero' => ['0.1'], 'sql' => ['12 or 1=1.1'],
            'huge id' => ['99999999999999999999.1'], 'huge count' => ['12.9999999'], 'new line' => ["12.1\n"],
        ];
    }

    public function test_it_has_a_most(): void
    {
        $this->assertSame(1000, Basket::of([1 => 999999])->lines[1]);
        $this->assertCount(20, Basket::read(implode('-', array_map(fn (int $i) => "$i.1", range(1, 5000))))->lines);
    }

    public function test_adding_and_taking_away(): void
    {
        $basket = Basket::of([5 => 1])->add(5, 2)->add(6, 1);

        $this->assertSame([5 => 3, 6 => 1], $basket->lines);
        $this->assertSame([6 => 1], $basket->set(5, 0)->lines);
    }
}
