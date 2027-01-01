<?php

namespace App\Modules\Writing;

use App\Modules\Beginning\Draft;
use App\Modules\Beginning\Kind;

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

    public function lines(array $facts): Written
    {
        if (str_contains($facts['name'], 'practice away')) {
            throw new WriterFailed('away');
        }

        return new Written(['lines' => [
            str_contains($facts['name'], 'practice claim') ? 'রোগ প্রতিরোধ করে' : 'উৎসবে পরুন, উপহারেও দিন', str_contains($facts['name'], 'practice claim') ? 'শেষ সুযোগ, দেরি করবেন না' : 'ছবিতে যেমন, হাতেও তেমন', 'ঘরে বসে অর্ডার করুন',
        ]], 90, 30);
    }

    public function design(array $facts): Written
    {
        return PracticeDesigner::answer($facts);
    }

    public function shop(array $facts): Written
    {
        $said = $facts['what_the_seller_said'];
        if (str_contains($said, 'practice away')) {
            throw new WriterFailed('away');
        }
        $draft = Draft::ofKind(Kind::in($said) ?? Kind::Other);

        return new Written(['headline' => $draft->headline, 'intro' => 'যা বলেছেন: '.mb_substr($said, 0, 100), 'categories' => $draft->categories, 'look' => $draft->look], 120, 60);
    }
}
