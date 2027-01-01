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

    /**
     * How a new shop could begin: headline, intro, categories and look.
     *
     * @param  array<string, string>  $facts  the name of the shop and what the owner said about it
     *
     * @throws WriterFailed
     */
    public function shop(array $facts): Written;

    /**
     * Three short lines for an ad picture.
     *
     * @param  array<string, string>  $facts  the product as it stands in the shop
     *
     * @throws WriterFailed
     */
    public function lines(array $facts): Written;

    /**
     * A wish about the looks of a shop, turned into steps from our own list.
     *
     * @param  array<string, mixed>  $facts  the design, the names of the goods and what the seller said
     *
     * @throws WriterFailed
     */
    public function design(array $facts): Written;
}
