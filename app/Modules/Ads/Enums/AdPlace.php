<?php

namespace App\Modules\Ads\Enums;

/** Where a shop counts what its ads bring. */
enum AdPlace: string
{
    case Meta = 'meta';
    case Tiktok = 'tiktok';
    case Google = 'google';

    public function label(): string
    {
        return match ($this) {
            self::Meta => 'Meta',
            self::Tiktok => 'TikTok',
            self::Google => 'Google Tag Manager',
        };
    }

    /** Orders can be told by our server too. Tag Manager only lives in the page. */
    public function takesKey(): bool
    {
        return $this !== self::Google;
    }

    /**
     * The number in what the seller typed. Most people paste the whole piece of
     * code that they were given, so it is looked for in there as well.
     */
    public function find(string $typed): ?string
    {
        [$alone, $inside] = match ($this) {
            self::Meta => ['/^\d{14,17}$/D', '/\bfbq\(\s*[\'"]init[\'"]\s*,\s*[\'"](\d{14,17})[\'"]/'],
            self::Tiktok => ['/^[A-Z0-9]{18,24}$/D', '/\bttq\.load\(\s*[\'"]([A-Z0-9]{18,24})[\'"]/'],
            self::Google => ['/^GTM-[A-Z0-9]{4,12}$/D', '/[\'"=](GTM-[A-Z0-9]{4,12})[\'"&]/'],
        };
        $typed = trim($typed);
        $short = $this === self::Meta ? (string) preg_replace('/\s+/', '', $typed) : strtoupper($typed);

        return match (true) {
            preg_match($alone, $short) === 1 => $short,
            preg_match($inside, $typed, $found) === 1 => $found[1],
            default => null,
        };
    }
}
