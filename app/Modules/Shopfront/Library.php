<?php

namespace App\Modules\Shopfront;

use App\Modules\Catalogue\PhotoStore;
use App\Modules\Shopfront\Models\ShopPicture;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/** The pictures of a shop, and where each of them stands. */
final class Library
{
    public function __construct(private readonly PhotoStore $store) {}

    /**
     * @param  bool  $whole  in the size it was made for, as for an ad
     * @return array{path: string, width: int, height: int}|null null if this is no picture that we can open
     */
    public function add(UploadedFile $file, bool $sign = false, bool $whole = false): ?array
    {
        $photo = $sign ? $this->store->sign($file) : $this->store->put($file, $whole ? PhotoStore::WHOLE : PhotoStore::SIZES[0]);
        if ($photo !== null) {
            ShopPicture::query()->create($photo);
        }

        return $photo;
    }

    /** Takes back what was put in a moment ago, because what it was for did not happen. */
    public function drop(string $path): void
    {
        ShopPicture::query()->where('path', $path)->delete();
        $this->store->drop($path);
    }

    /**
     * One that is there already. It is held until the end of the transaction, so nobody deletes it meanwhile.
     *
     * @return array{path: string, width: int, height: int}|null
     */
    public function choose(int $id): ?array
    {
        $one = ShopPicture::query()->lockForUpdate()->find($id);

        if ($one === null) {
            return null;
        }
        // An ad is larger than a page needs. For a page only its shape counts.
        $scale = min(1, PhotoStore::SIZES[0] / max($one->width, $one->height));

        return ['path' => $one->path, 'width' => max(1, (int) round($one->width * $scale)), 'height' => max(1, (int) round($one->height * $scale))];
    }

    /** @return bool false if it is still used somewhere */
    public function delete(ShopPicture $picture): bool
    {
        $gone = DB::transaction(function () use ($picture): bool {
            $held = ShopPicture::query()->lockForUpdate()->find($picture->id);

            return $held === null || (self::used($held->path) === [] && (bool) $held->delete());
        });
        $gone && $this->store->drop($picture->path);

        return $gone;
    }

    /**
     * @return array<string, list<string>> path => places: logo, now, news, draft, old
     */
    public static function used(?string $path = null): array
    {
        $rows = DB::select(<<<'SQL'
            select distinct path, place from (
                select logo as path, 'logo' as place from shop_fronts where shop_id = current_shop()
                union all select picture, 'now' from shop_fronts where shop_id = current_shop()
                union all select photo, 'news' from posts where shop_id = current_shop()
                union all select jsonb_path_query(sections, '$[*].photo.path') #>> '{}', 'now' from shop_fronts where shop_id = current_shop()
                union all select jsonb_path_query(draft, '$.photo.path') #>> '{}', 'draft' from design_turns where shop_id = current_shop() and closed_at is null
                union all select jsonb_path_query(draft, '$.sections[*].photo.path') #>> '{}', 'draft' from design_turns where shop_id = current_shop() and closed_at is null
                union all select photo ->> 'path', 'draft' from design_turns where shop_id = current_shop() and closed_at is null
                union all select jsonb_path_query(design, '$.photo.path') #>> '{}', 'old' from design_versions where shop_id = current_shop()
                union all select jsonb_path_query(design, '$.sections[*].photo.path') #>> '{}', 'old' from design_versions where shop_id = current_shop()
            ) every where path is not null and (?::text is null or path = ?)
            SQL, [$path, $path]);
        $used = [];
        foreach ($rows as $row) {
            $used[$row->path][] = $row->place;
        }

        return $used;
    }
}
