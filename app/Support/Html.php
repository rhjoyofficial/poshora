<?php

namespace App\Support;

/**
 * Finds tags in a page of a stranger. Straight through and never back, so a page that
 * is made to be slow to read is not.
 */
final class Html
{
    private const MOST_TAGS = 5000;

    private const LONGEST_TAG = 8000;

    private readonly string $small;

    public function __construct(private readonly string $page)
    {
        $this->small = strtolower($page);
    }

    /** @return list<string> the inside of each tag of this name */
    public function tags(string $name): array
    {
        return array_column($this->find($name), 0);
    }

    /** @return list<string> what stands between <script ...> and </script>, where the tag has this word */
    public function scripts(string $word): array
    {
        $texts = [];
        $from = 0;
        foreach ($this->find('script') as [$tag, $end]) {
            if ($end < $from) {
                continue;
            }
            $close = strpos($this->small, '</script', $end);
            if ($close === false) {
                break;
            }
            stripos($tag, $word) !== false && $texts[] = substr($this->page, $end, $close - $end);
            $from = $close;
        }

        return $texts;
    }

    /** The value of one attribute of a tag. */
    public static function value(string $tag, string $attribute): ?string
    {
        return preg_match('/(?:^|[\s"\'])'.$attribute.'\s*+=\s*+(?:"([^"]*+)"|\'([^\']*+)\'|([^\s"\'>]++))/i', $tag, $found, PREG_UNMATCHED_AS_NULL) === 1
            ? trim(html_entity_decode($found[1] ?? $found[2] ?? $found[3] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8')) : null;
    }

    /** @return list<array{string, int}> the inside of the tag, and where the tag ends */
    private function find(string $name): array
    {
        $found = [];
        $at = 0;
        for ($i = 0; $i < self::MOST_TAGS; $i++) {
            $next = strpos($this->small, "<$name", $at);
            if ($next === false) {
                break;
            }
            $at = $next + strlen($name) + 1;
            $tag = substr($this->page, $at, self::LONGEST_TAG);
            $end = strpos($tag, '>');
            // "<a" is also the beginning of "<article".
            if ($end !== false && ($end === 0 || ctype_space($tag[0]) || $tag[0] === '/')) {
                $found[] = [substr($tag, 0, $end), $at + $end + 1];
            }
        }

        return $found;
    }
}
