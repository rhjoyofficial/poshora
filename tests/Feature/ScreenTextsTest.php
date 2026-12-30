<?php

namespace Tests\Feature;

use Illuminate\Support\Arr;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/** A text that is missing would show its own code on the screen. */
final class ScreenTextsTest extends TestCase
{
    public function test_every_text_a_screen_asks_for_is_there_in_both_languages(): void
    {
        $all = ['bn' => (array) trans('ui', [], 'bn'), 'en' => (array) trans('ui', [], 'en')];
        $seen = 0;

        foreach (Finder::create()->files()->in(resource_path('js'))->name(['*.tsx', '*.ts']) as $file) {
            // t('a/b') and the fixed beginning of t(`a/${b}`), also inside "yes ? 'a/b' : 'a/c'".
            preg_match_all('/\bt\(((?:[^()]|\([^()]*\))*)\)/', $file->getContents(), $calls);
            foreach ($calls[1] as $call) {
                preg_match_all('/`([a-z_]+(?:\/[a-z_]+)*)\/\$\{/', $call, $starts);
                $call = (string) preg_replace('/\$\{[^}]*\}/', '', $call);
                preg_match_all("/'([a-z_]+(?:\\/[a-z_]+)*)'(?!\\s*[\\]:=])/", (string) preg_replace('/,\s*\{.*$/s', '', $call), $whole);

                foreach ($all as $language => $texts) {
                    foreach ($whole[1] as $path) {
                        if (preg_match("/[=!]== '".preg_quote($path, '/')."'/", $call) === 1) {
                            continue;
                        }
                        $seen++;
                        $this->assertIsString(self::find($texts, $path), "$path is missing in $language, asked for in {$file->getFilename()}");
                    }
                    foreach ($starts[1] as $path) {
                        $this->assertIsArray(self::find($texts, $path), "$path is missing in $language, asked for in {$file->getFilename()}");
                    }
                }
            }
        }
        $this->assertGreaterThan(500, $seen);
    }

    public function test_both_languages_have_the_same_texts(): void
    {
        foreach (glob(lang_path('bn/*.php')) ?: [] as $file) {
            $name = basename($file, '.php');
            $keys = fn (string $language) => array_keys(Arr::dot(require lang_path("$language/$name.php")));
            $this->assertEqualsCanonicalizing($keys('bn'), $keys('en'), $name);
        }
    }

    /** @param array<mixed> $texts */
    private static function find(array $texts, string $path): mixed
    {
        foreach (explode('/', $path) as $part) {
            $texts = is_array($texts) ? ($texts[$part] ?? null) : null;
        }

        return $texts;
    }
}
