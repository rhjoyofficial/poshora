<?php

namespace App\Modules\Shops\Enums;

enum Permission: string
{
    case Orders = 'orders';
    case Customers = 'customers';
    case Inbox = 'inbox';
    case Packing = 'packing';
    case Couriers = 'couriers';
    case Products = 'products';
    case Purchases = 'purchases';
    case CourierMoney = 'courier_money';
    case Costs = 'costs';
    case Reports = 'reports';
    case Design = 'design';
    case Settings = 'settings';
    case Domain = 'domain';
    case Staff = 'staff';
    case Billing = 'billing';
    case CloseShop = 'close_shop';

    /** These stay with the owner. They cannot be given to anybody else. */
    public function isOwnerOnly(): bool
    {
        return in_array($this, [self::Domain, self::Staff, self::Billing, self::CloseShop], true);
    }

    /** @return list<self> */
    public static function thatCanBeGiven(): array
    {
        return array_values(array_filter(self::cases(), fn (self $p) => ! $p->isOwnerOnly()));
    }
}
