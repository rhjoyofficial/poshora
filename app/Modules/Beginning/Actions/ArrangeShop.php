<?php

namespace App\Modules\Beginning\Actions;

use App\Modules\Beginning\Draft;
use App\Modules\Catalogue\Models\Category;
use App\Modules\Design\Design;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Shops\Models\Shop;
use App\Support\Audit\AuditLog;
use App\Support\Stamp;
use Illuminate\Support\Facades\DB;

/** Puts the first look, words and categories into a shop that buyers cannot see yet. */
final class ArrangeShop
{
    public const FIELDS = ['look', 'headline', 'intro', 'delivery_dhaka', 'delivery_outside', 'phone', 'show_phone', 'site', 'sells'];

    public function __construct(private readonly AuditLog $audit) {}

    /**
     * @param  array<string, mixed>  $front
     * @param  list<string>  $categories
     * @param  array<string, mixed>|null  $section  one more than every shop has, put in once
     * @return bool false if the shop has opened in the meantime
     */
    public function __invoke(Shop $shop, array $front, array $categories, mixed $seen, ?array $section = null): bool
    {
        return DB::transaction(function () use ($shop, $front, $categories, $seen, $section): bool {
            // The same lock as opening the shop takes.
            $row = ShopFront::query()->lockForUpdate()->firstOrFail();
            if (Shop::query()->whereKey($shop->id)->value('status') !== 'draft') {
                return false;
            }
            Stamp::check($row, self::FIELDS, $seen);
            $sections = $row->sections;
            if (($front['site'] ?? $row->site) !== $row->site) {
                $sections = array_values(array_filter($sections, fn (array $one) => ! in_array($one['id'], Draft::OWN, true)));
            }
            if ($section !== null && ! in_array($section['kind'], array_column($sections, 'kind'), true) && count($sections) < Design::SECTIONS) {
                $sections[] = $section;
            }
            $front['sections'] = $sections;
            $row->update($front);

            $added = [];
            foreach ($categories as $i => $name) {
                // A name that is there already, in big or small letters, is passed over.
                $new = Category::query()->insertOrIgnore(['shop_id' => $shop->id, 'name' => $name, 'position' => $i, 'created_at' => now(), 'updated_at' => now()]);
                $new > 0 && $added[] = $name;
            }
            // The phone itself stays out of the log.
            $this->audit->write('shop.arranged', $row, null, ['look' => $row->look, 'categories' => $added, 'site' => $row->site->value]);

            return true;
        });
    }
}
