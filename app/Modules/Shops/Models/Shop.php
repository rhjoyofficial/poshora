<?php

namespace App\Modules\Shops\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $name
 * @property string $slug
 * @property string $status
 * @property list<string> $menus_off
 * @property Carbon|null $closed_at
 */
class Shop extends Model
{
    /** What can be taken out of the menu. Today, orders and settings always stay. */
    public const MENUS = ['inbox', 'products', 'stock', 'reviews', 'customers', 'couriers', 'returns', 'payouts', 'purchases', 'accounts', 'offers', 'look', 'staff'];

    /** Days in which a closed shop can be opened again. */
    public const DAYS_TO_TURN_BACK = 30;

    protected $fillable = ['name', 'slug', 'status', 'menus_off'];

    protected $casts = ['menus_off' => 'array', 'closed_at' => 'datetime'];

    protected $attributes = ['menus_off' => '[]'];

    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    public function address(): string
    {
        return $this->slug.'.'.config('poshora.shop_domain');
    }

    /** The name an own domain must point to. Different for every shop, so it proves the choice. */
    public function domainTarget(): string
    {
        return $this->slug.'.'.config('poshora.domains.target');
    }
}
