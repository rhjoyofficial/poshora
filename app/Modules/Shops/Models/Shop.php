<?php

namespace App\Modules\Shops\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $name
 * @property string $slug
 * @property string $status
 * @property list<string> $menus_off
 * @property Carbon|null $closed_at
 * @property Carbon|null $forgotten_at
 */
class Shop extends Model
{
    /** What can be taken out of the menu. Today, orders and settings always stay. */
    public const MENUS = ['inbox', 'products', 'stock', 'reviews', 'customers', 'couriers', 'returns', 'payouts', 'purchases', 'accounts', 'offers', 'look', 'staff'];

    /** Days in which a closed shop can be opened again. */
    public const DAYS_TO_TURN_BACK = 30;

    protected $fillable = ['name', 'slug', 'status', 'menus_off'];

    protected $casts = ['menus_off' => 'array', 'closed_at' => 'datetime', 'forgotten_at' => 'datetime'];

    protected $attributes = ['menus_off' => '[]'];

    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    /**
     * Of a deleted shop only our bills are left. For everybody else it is not there any more.
     *
     * @param  Builder<Shop>|Shop|Relation<Shop, Model, mixed>  $query
     */
    public function resolveRouteBindingQuery($query, $value, $field = null)
    {
        return parent::resolveRouteBindingQuery($query, $value, $field)->whereNull('forgotten_at');
    }

    /** Until when a closed shop is still there. */
    public function lastDay(): Carbon
    {
        return ($this->closed_at ?? now())->copy()->addDays(self::DAYS_TO_TURN_BACK);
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
