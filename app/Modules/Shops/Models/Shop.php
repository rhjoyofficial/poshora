<?php

namespace App\Modules\Shops\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $name
 * @property string $slug
 * @property string $status
 */
class Shop extends Model
{
    protected $fillable = ['name', 'slug', 'status'];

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
