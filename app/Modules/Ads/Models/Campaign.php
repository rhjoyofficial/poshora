<?php

namespace App\Modules\Ads\Models;

use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

/**
 * Ads that belong together, as the ad account names them, or as a person of the shop does.
 *
 * @property int $id
 * @property string $place
 * @property string|null $outside_id
 * @property string $name
 */
class Campaign extends Model
{
    use BelongsToShop;

    public const UPDATED_AT = null;

    public const PLACES = ['meta', 'tiktok', 'google', 'other'];

    /** A shop with more than this has a machine that makes them up. */
    public const MOST = 2000;

    protected $fillable = ['place', 'outside_id', 'name'];

    /**
     * Finds it by their number or makes it.
     *
     * @param  bool  $sure  the ad account itself says the name. Anybody can write one into a link, so that one only fills a gap.
     */
    public static function known(string $place, string $outsideId, ?string $name, bool $sure = false): ?self
    {
        $name = $name === null || trim($name) === '' ? null : mb_substr(trim($name), 0, 120);
        $found = self::query()->where('place', $place)->where('outside_id', $outsideId)->first();
        if ($found === null) {
            if (self::query()->count() >= self::MOST) {
                return null;
            }
            $found = self::query()->createOrFirst(['place' => $place, 'outside_id' => $outsideId], ['name' => $name ?? $outsideId]);
        }
        if ($name !== null && $found->name !== $name && ($sure || $found->name === $outsideId)) {
            $found->update(['name' => $name]);
        }

        return $found;
    }
}
