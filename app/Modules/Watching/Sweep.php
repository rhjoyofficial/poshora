<?php

namespace App\Modules\Watching;

use App\Modules\Calls\SoundStore;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\StorageAttributes;

/**
 * Files that no row speaks of: a server that stopped between the file and its row leaves one behind.
 * They cost money, and a photo of somebody's home must not outlive what it was sent for.
 */
final class Sweep
{
    public const DISKS = ['photos', 'private_photos', SoundStore::DISK];

    /** A younger one may belong to work that is not finished. */
    private const DAYS = 7;

    /** So many at once are more likely a fault of ours than true leftovers. */
    private const MANY = 50;

    private const PART = 0.05;

    /**
     * @param  bool  $sure  a person has looked at the list
     * @return array{old: int, unused: int, files: int, stopped: bool} of names, and of files that went
     */
    public function disk(string $disk, bool $delete, bool $sure = false): array
    {
        $old = $this->old($disk);
        $unused = $old === [] ? [] : array_flip(array_map(strval(...), DB::table(DB::raw('unused_files(?::text[])'))->setBindings(['{'.implode(',', array_keys($old)).'}'])->pluck('unused_files')->all()));
        $stopped = $delete && ! $sure && count($unused) > self::MANY && count($unused) > self::PART * count($old);
        if ($stopped) {
            Log::critical('The sweep of '.$disk.' found '.count($unused).' of '.count($old).' files unneeded and stopped (files:sweep)');
        }
        $files = 0;
        foreach ($delete && ! $stopped && $unused !== [] ? $this->files($disk) : [] as $name => $file) {
            if (isset($unused[$name])) {
                Storage::disk($disk)->delete($file->path());
                $files++;
            }
        }

        return ['old' => count($old), 'unused' => count($unused), 'files' => $files, 'stopped' => $stopped];
    }

    /** @return array<string, true> names whose files are all old enough */
    private function old(string $disk): array
    {
        [$old, $young] = [[], []];
        $line = now()->subDays(self::DAYS)->getTimestamp();
        foreach ($this->files($disk) as $name => $file) {
            ($file->lastModified() ?? PHP_INT_MAX) < $line ? $old[$name] = true : $young[$name] = true;
        }

        return array_diff_key($old, $young);
    }

    /** @return iterable<string, StorageAttributes> name => file. Whatever has no name of ours is not ours to judge. */
    private function files(string $disk): iterable
    {
        foreach (Storage::disk($disk)->getDriver()->listContents('', false) as $file) {
            if ($file->isFile() && preg_match('/^([a-z0-9]{32,40})(?:-(?:\d+|icon))?\.[a-z0-9]{3,4}$/D', $file->path(), $found) === 1) {
                // A name of digits alone would turn into a number as a key. It starts with a letter somewhere in 32 signs.
                yield $found[1] => $file;
            }
        }
    }
}
