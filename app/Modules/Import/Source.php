<?php

namespace App\Modules\Import;

use App\Support\StrangerSite;

/** One way in which a site tells about its products. */
interface Source
{
    /**
     * @param  string  $address  what the person typed, cleaned
     * @return iterable<Found>|null null if this site does not speak this way
     */
    public function read(StrangerSite $site, string $address): ?iterable;
}
