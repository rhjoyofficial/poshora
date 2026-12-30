<?php

namespace App\Modules\Stock\Enums;

enum Kind: string
{
    case Opening = 'opening';
    case Bought = 'bought';
    case Sold = 'sold';
    case Returned = 'returned';
    case Damaged = 'damaged';
    case Lost = 'lost';
    case Corrected = 'corrected';
    case Cost = 'cost';
    /** To the supplier again, at the price it came for. */
    case SentBack = 'sent_back';
}
