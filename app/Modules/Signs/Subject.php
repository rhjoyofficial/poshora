<?php

namespace App\Modules\Signs;

/** What is drawn for credits. The names are those in the table of turns. */
enum Subject: string
{
    case Logo = 'logo';
    /** An empty scene that stands behind a product on an ad. */
    case Ground = 'ground';

    /** A scene is larger than a sign and costs the more at the company, so there are fewer for the same credits. */
    public function many(): int
    {
        return $this === self::Logo ? 4 : 2;
    }
}
