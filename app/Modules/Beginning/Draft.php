<?php

namespace App\Modules\Beginning;

/** How a new shop could begin. It is only shown: the owner changes it and says yes. */
final readonly class Draft
{
    /** @param  list<string>  $categories */
    public function __construct(public string $look, public string $headline, public string $intro, public array $categories, public bool $written = false) {}

    public static function ofKind(Kind $kind): self
    {
        // Asked for together: an empty list on its own counts as a missing text.
        /** @var array{headline: string, categories: list<string>} $words */
        $words = __("first.kind.$kind->value");

        return new self($kind->look(), $words['headline'], __('first.intro'), $words['categories']);
    }
}
