<?php

namespace App\Modules\Shops\Enums;

enum Role: string
{
    case Owner = 'owner';
    case Manager = 'manager';
    case OrderStaff = 'order_staff';
    case Packer = 'packer';
    case Accounts = 'accounts';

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
            self::Accounts => in_array($permission, [Permission::CourierMoney, Permission::Costs, Permission::Reports], true),
        };
    }
}
