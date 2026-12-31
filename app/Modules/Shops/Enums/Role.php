<?php

namespace App\Modules\Shops\Enums;

enum Role: string
{
    case Owner = 'owner';
    case Manager = 'manager';
    case OrderStaff = 'order_staff';
    case Packer = 'packer';
    case Accounts = 'accounts';

    /** One of us, for as long as the owner lets us look. Nobody in a shop has this role, and it is never stored. */
    case Support = 'support';

    /** @return list<self> */
    public static function forStaff(): array
    {
        return [self::Manager, self::OrderStaff, self::Packer, self::Accounts];
    }

    public function allows(Permission $permission): bool
    {
        return match ($this) {
            self::Owner => true,
            self::Manager => ! $permission->isOwnerOnly(),
            self::OrderStaff => in_array($permission, [Permission::Orders, Permission::Customers, Permission::Inbox, Permission::Packing], true),
            self::Packer => $permission === Permission::Packing,
            self::Support => ! $permission->isOwnerOnly() && $permission !== Permission::Inbox,
            self::Accounts => in_array($permission, [Permission::CourierMoney, Permission::Costs, Permission::Reports], true),
        };
    }
}
