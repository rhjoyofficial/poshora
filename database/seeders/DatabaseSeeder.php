<?php

namespace Database\Seeders;

use App\Modules\Accounts\Models\User;
use App\Modules\Catalogue\Models\Category;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\Variant;
use App\Modules\Shops\Actions\CreateShop;
use App\Modules\Shops\Actions\InviteStaff;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Shop;
use App\Modules\Stock\Enums\Kind;
use App\Modules\Stock\StockBook;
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

        $tenant->actAs($owner->id);
        $tenant->run($shop, $this->products(...));
    }

    private function products(): void
    {
        $book = app(StockBook::class);
        // name, category, option, low level, [kind, price, cost, pieces] in taka
        $all = [
            ['টাঙ্গাইল তাঁতের শাড়ি', 'শাড়ি', 'রঙ', 4, [['নীল', 1850, 1120, 6], ['লাল', 1850, 1120, 9], ['সবুজ', 1850, 1120, 5], ['হলুদ', 1850, 1120, 5]]],
            ['নকশি কাঁথা, বড়', 'কাঁথা', null, null, [['', 3700, 2450, 5]]],
            ['সুতি পাঞ্জাবি, হাতে কাজ', 'পাঞ্জাবি', 'সাইজ', 3, [['40', 2350, 1550, 1], ['42', 2350, 1550, 1], ['44', 2350, 1550, 0]]],
            ['ছাপা পাটের ব্যাগ', 'ব্যাগ', null, null, [['', 480, 270, 0]]],
            ['মাটির মগ', 'ঘর', null, null, [['', 220, null, null]]],
        ];

        foreach ($all as [$name, $category, $option, $low, $kinds]) {
            $product = Product::query()->create([
                'name' => $name, 'status' => 'live', 'option1_name' => $option,
                'category_id' => Category::query()->firstOrCreate(['name' => $category])->id,
            ]);
            foreach ($kinds as $i => [$kind, $price, $cost, $pieces]) {
                $variant = Variant::query()->create(['product_id' => $product->id, 'option1' => $kind, 'price' => $price * 100, 'low_at' => $low, 'position' => $i]);
                if ($pieces !== null) {
                    $book->move($variant->id, Kind::Opening, $pieces, $cost === null ? null : $cost * 100);
                }
            }
        }
    }
}
