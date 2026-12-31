<?php

namespace App\Modules\Bin;

use App\Modules\Shops\Enums\Permission;

enum BinKind: string
{
    /** The database empties the bin after the same time. */
    public const DAYS = 30;

    case Orders = 'orders';
    case Products = 'products';
    case Pages = 'pages';

    /** Who may change a thing may also put it in the bin and bring it back. */
    public function right(): Permission
    {
        return $this === self::Orders ? Permission::Orders : Permission::Products;
    }
}
