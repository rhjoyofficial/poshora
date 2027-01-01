<?php

namespace App\Modules\Beginning;

use App\Modules\Shopfront\Site;
use App\Support\Words;

/** How a new shop could begin. It is only shown: the owner changes it and says yes. */
final readonly class Draft
{
    /** @param  list<string>  $categories */
    public function __construct(public string $look, public string $headline, public string $intro, public array $categories, public bool $written = false, public ?Site $site = null, public bool $sells = true) {}

    /** The kinds that do not begin with goods. */
    public const SITES = [Site::Restaurant, Site::School, Site::Doctor, Site::Travel, Site::News, Site::Company];

    /** What the first page puts in by itself. Another choice there takes it out again. */
    public const OWN = ['news1', 'askus1'];

    /** A site that is no shop begins with its own words, and with a form if visitors ask for something there. */
    public static function ofSite(Site $site, string $about): self
    {
        /** @var array{headline: string, intro: string} $words */
        $words = __("first.site.$site->value");

        return new self('loom', $words['headline'], $about === '' ? $words['intro'] : Words::cut($about, 200), [], site: $site, sells: $site->sells());
    }

    /** @return array<string, mixed>|null the section that such a site begins with */
    public static function sectionOf(Site $site): ?array
    {
        if ($site === Site::News) {
            return ['id' => 'news1', 'kind' => 'posts', 'title' => ''];
        }
        /** @var array{form?: string, form_text?: string} $words */
        $words = __("first.site.$site->value");
        $ask = match ($site) {
            Site::Restaurant => ['date', 'time', 'people', 'message'],
            Site::Doctor => ['date', 'time'],
            Site::Travel => ['date', 'people', 'message'],
            default => ['message'],
        };

        return isset($words['form']) ? ['id' => 'askus1', 'kind' => 'form', 'title' => $words['form'], 'text' => $words['form_text'] ?? '', 'ask' => $ask] : null;
    }

    public static function ofKind(Kind $kind): self
    {
        // Asked for together: an empty list on its own counts as a missing text.
        /** @var array{headline: string, categories: list<string>} $words */
        $words = __("first.kind.$kind->value");

        return new self($kind->look(), $words['headline'], __('first.intro'), $words['categories']);
    }
}
