<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

final class CleanTextTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Route::post('/echo', fn (Request $request) => response()->json($request->input('name')));
    }

    private function cleaned(string $text): string
    {
        return (string) $this->postJson('/echo', ['name' => $text])->json();
    }

    public function test_a_very_long_run_of_marks_does_not_keep_the_server_busy(): void
    {
        $start = hrtime(true);
        $text = $this->cleaned('a'.str_repeat("\u{0301}\u{0316}", 100_000).'b');

        $this->assertLessThan(2.0, (hrtime(true) - $start) / 1e9);
        $this->assertLessThan(20, mb_strlen($text));
        $this->assertStringEndsWith('b', $text);
    }

    public function test_bangla_letters_come_out_the_same_however_they_were_typed(): void
    {
        foreach (["\u{09DC}" => "\u{09A1}\u{09BC}", "\u{09DD}" => "\u{09A2}\u{09BC}", "\u{09DF}" => "\u{09AF}\u{09BC}", "\u{0995}\u{09CB}" => "\u{0995}\u{09C7}\u{09BE}"] as $one => $two) {
            $this->assertSame([$one, $one], [$this->cleaned($one), $this->cleaned($two)]);
        }
        $this->assertSame("\u{09B0}\u{200D}\u{09CD}\u{09AF}\u{09BE}\u{09AC}", $this->cleaned("\u{09B0}\u{200D}\u{09CD}\u{09AF}\u{09BE}\u{09AC}"));
    }
}
