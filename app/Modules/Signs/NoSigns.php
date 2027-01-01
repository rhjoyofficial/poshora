<?php

namespace App\Modules\Signs;

use App\Modules\Writing\WriterFailed;

final class NoSigns implements SignMaker
{
    public function isThere(): bool
    {
        return false;
    }

    public function draw(string $about, string $colour): Drawn
    {
        throw new WriterFailed('off');
    }

    public function scenes(string $about): Drawn
    {
        throw new WriterFailed('off');
    }
}
