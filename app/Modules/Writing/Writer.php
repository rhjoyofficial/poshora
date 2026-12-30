<?php

namespace App\Modules\Writing;

/** Somebody who writes for a seller. It only gives back text: it can look up and change nothing. */
interface Writer
{
    public function isThere(): bool;

    /**
     * @param  array<string, string>  $facts  what the seller typed about the product
     * @param  string|null  $photo  a small WebP picture, without the place it was taken
     * @param  list<string>  $without  words that must not come again
     *
     * @throws WriterFailed
     */
    public function product(array $facts, ?string $photo, array $without = []): Written;
}
