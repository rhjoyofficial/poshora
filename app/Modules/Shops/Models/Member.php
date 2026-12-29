<?php

namespace App\Modules\Shops\Models;

use App\Modules\Shops\Enums\Permission;
use App\Modules\Shops\Enums\Role;
use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One person's seat in one shop.
 *
 * @property int $id
 * @property int $shop_id
 * @property int|null $user_id
 * @property string $phone
 * @property string|null $name
 * @property Role $role
 * @property string $status
 * @property int $times_declined
 * @property Carbon|null $declined_at
 * @property Collection<int, MemberPermission> $adjustments
 */
class Member extends Model
{
    use BelongsToShop;

    protected $table = 'shop_members';

    protected $fillable = ['user_id', 'phone', 'name', 'role', 'status', 'joined_at'];

    protected $casts = ['role' => Role::class, 'joined_at' => 'datetime', 'declined_at' => 'datetime'];

    /** @return HasMany<MemberPermission, $this> */
    public function adjustments(): HasMany
    {
        return $this->hasMany(MemberPermission::class);
    }

    public function may(Permission $permission): bool
    {
        if ($this->status !== 'active') {
            return false;
        }

        if ($this->role === Role::Owner || $permission->isOwnerOnly()) {
            return $this->role === Role::Owner;
        }

        return $this->adjustments->firstWhere('permission', $permission)->allowed
            ?? $this->role->allows($permission);
    }

    /** @return list<string> */
    public function permissions(): array
    {
        return array_values(array_map(
            fn (Permission $p) => $p->value,
            array_filter(Permission::cases(), fn (Permission $p) => $this->may($p)),
        ));
    }
}
