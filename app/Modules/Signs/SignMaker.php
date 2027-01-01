<?php

namespace App\Modules\Signs;

use App\Modules\Writing\WriterFailed;

interface SignMaker
{
    public function isThere(): bool;

    /**
     * Four signs without a letter in them: no machine writes Bangla right in a picture.
     *
     * @param  string  $about  what the shop sells, in the words of the seller
     * @param  string  $colour  as #25357f
     *
     * @throws WriterFailed
     */
    public function draw(string $about, string $colour): Drawn;
}
