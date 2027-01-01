<?php

namespace App\Modules\Writing;

/** Nobody is set up. Every page works without. */
final class NoWriter implements Writer
{
    public function isThere(): bool
    {
        return false;
    }

    public function product(array $facts, ?string $photo, array $without = []): Written
    {
        throw new WriterFailed('off');
    }

    public function shop(array $facts): Written
    {
        throw new WriterFailed('off');
    }

    public function lines(array $facts): Written
    {
        throw new WriterFailed('off');
    }

    public function design(array $facts): Written
    {
        throw new WriterFailed('off');
    }
}
