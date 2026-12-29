<?php

namespace App\Modules\Shops\Models;

use App\Modules\Shops\Enums\Permission;
use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

/**
 * Only the difference from the role is stored.
 *
 * @property Permission $permission
 * @property bool $allowed
 */
class MemberPermission extends Model
{
    use BelongsToShop;

    protected $fillable = ['member_id', 'permission', 'allowed'];

    protected $casts = ['permission' => Permission::class, 'allowed' => 'boolean'];
}
