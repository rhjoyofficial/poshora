<?php

namespace App\Modules\Shops\Actions;

use App\Modules\Accounts\Models\User;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use App\Support\Audit\AuditLog;
use App\Support\Tenancy\Tenant;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class CreateShop
{
    public function __construct(private readonly Tenant $tenant, private readonly AuditLog $audit) {}

    public function __invoke(User $owner, string $name, string $slug): Shop
    {
        try {
            return DB::transaction(function () use ($owner, $name, $slug): Shop {
                // Locked, so shops opened at the same moment are counted one by one.
                User::query()->lockForUpdate()->findOrFail($owner->id);
                $this->stopAtTheLimit($owner);

                $shop = Shop::query()->create(['name' => $name, 'slug' => $slug]);

                $this->tenant->run($shop, function () use ($owner, $shop): void {
                    Member::query()->create([
                        'user_id' => $owner->id,
                        'phone' => $owner->phone,
                        'name' => $owner->name,
                        'role' => Role::Owner,
                        'status' => 'active',
                        'joined_at' => now(),
                    ]);
                    $this->audit->write('shop.opened', $shop, after: $shop->only('name', 'slug'));
                });

                return $shop;
            });
        } catch (UniqueConstraintViolationException) {
            // Two people can pick the same address in the same second.
            throw ValidationException::withMessages(['slug' => __('shops.address_taken')]);
        }
    }

    /** Good addresses are scarce, so nobody may collect them. */
    private function stopAtTheLimit(User $owner): void
    {
        $owned = DB::table('shop_members')->where('user_id', $owner->id)->where('role', Role::Owner->value)->count();

        if ($owned >= config('poshora.shops_per_person')) {
            throw ValidationException::withMessages(['slug' => __('shops.too_many')]);
        }
    }
}
