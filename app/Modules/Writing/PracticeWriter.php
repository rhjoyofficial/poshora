<?php

namespace App\Modules\Writing;

/** Stands in on this computer, so the pages can be tried without an account and without cost. */
final class PracticeWriter implements Writer
{
    public function isThere(): bool
    {
        return true;
    }

    public function product(array $facts, ?string $photo, array $without = []): Written
    {
        $name = $facts['name'];
        // Names that let us see what happens on a bad day.
        if (str_contains($name, 'practice away')) {
            throw new WriterFailed('away');
        }
        if (str_contains($name, 'practice busy')) {
            throw new WriterFailed('busy');
        }
        $claim = str_contains($name, 'practice claim') && $without === [] ? ' রোগ প্রতিরোধ করে।' : '';
        $seen = $photo === null ? 'ছবি দিলে আরও ভালো লেখা যাবে।' : 'ছবিতে যেমন দেখছেন, জিনিসটা তেমনই।';
        $kinds = ($facts['kinds'] ?? '') === '' ? '' : " পাওয়া যাচ্ছে: {$facts['kinds']}।";

        return new Written(['description' => "{$name}। {$seen}{$claim}{$kinds}"], 100, 40);
    }
}
