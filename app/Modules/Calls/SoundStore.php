<?php

namespace App\Modules\Calls;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** The files of recorded calls. */
final class SoundStore
{
    public const DISK = 'call_sounds';

    /** The longest call in the plainest form is below this. */
    public const MOST_BYTES = 20_000_000;

    public const KINDS = ['mp3' => 'audio/mpeg', 'wav' => 'audio/wav', 'ogg' => 'audio/ogg'];

    /** A name for a new file. Null when this is no sound. */
    public static function name(string $bytes): ?string
    {
        $kind = self::kind($bytes);

        return $kind === null || strlen($bytes) > self::MOST_BYTES ? null : Str::lower(Str::random(40)).".$kind";
    }

    /** The file goes first: if we stop in between, the name is still there for the next time. */
    public static function dropLost(): void
    {
        for ($round = 0; $round < 20 && ($lost = DB::table('lost_sounds')->limit(500)->pluck('name'))->isNotEmpty(); $round++) {
            foreach ($lost as $name) {
                Storage::disk(self::DISK)->delete($name);
                DB::table('lost_sounds')->where('name', $name)->delete();
            }
        }
    }

    /** By what is in it, never by what somebody calls it. */
    private static function kind(string $bytes): ?string
    {
        return match (true) {
            str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WAVE' => 'wav',
            str_starts_with($bytes, 'OggS') => 'ogg',
            str_starts_with($bytes, 'ID3') || preg_match('/^\xFF[\xE2-\xFB]/', $bytes) === 1 => 'mp3',
            default => null,
        };
    }
}
