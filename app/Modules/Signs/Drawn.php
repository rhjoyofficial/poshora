<?php

namespace App\Modules\Signs;

final readonly class Drawn
{
    /** @param list<string> $files what is in each picture file */
    public function __construct(public array $files, public int $read = 0, public int $wrote = 0) {}
}
