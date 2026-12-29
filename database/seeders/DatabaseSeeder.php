<?php

namespace Database\Seeders;

use App\Modules\Accounts\Models\User;
use App\Modules\Shops\Actions\CreateShop;
use App\Modules\Shops\Actions\InviteStaff;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Shop;
use App\Support\Tenancy\Tenant;
use Illuminate\Database\Seeder;
use RuntimeException;

/** Invented people and an invented shop, for local work only. */
class DatabaseSeeder extends Seeder
{
    public function run(CreateShop $createShop, InviteStaff $invite, Tenant $tenant): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('Sample data is for local work only.');
        }

        if (Shop::query()->where('slug', 'rongdhonu')->exists()) {
            return;
        }

        $owner = User::query()->firstOrCreate(['phone' => '+8801700000001'], ['name' => 'সাবরিনা']);
        $shop = $createShop($owner->refresh(), 'রঙধনু শাড়ি ঘর', 'rongdhonu');

        $tenant->run($shop, function () use ($invite): void {
            $invite('ইমরান', '+8801700000002', Role::Packer);
            $invite('মৌসুমী', '+8801700000003', Role::OrderStaff);
            $invite('কামাল', '+8801700000004', Role::Accounts);
        });
    }
}
