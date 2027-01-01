<?php

namespace App\Modules\Shopfront;

/** What somebody makes a site for. It decides how the site begins. Changing it later deletes nothing. */
enum Site: string
{
    case Shop = 'shop';
    case Single = 'single';
    case Restaurant = 'restaurant';
    case School = 'school';
    case Doctor = 'doctor';
    case Travel = 'travel';
    case News = 'news';
    case Company = 'company';

    /** A shop with goods to send. The others may sell as well, but not such goods. */
    public function isShop(): bool
    {
        return $this === self::Shop || $this === self::Single;
    }

    /** Whether such a site usually has a basket. The owner decides. */
    public function sells(): bool
    {
        return in_array($this, [self::Shop, self::Single, self::Restaurant], true);
    }
}
