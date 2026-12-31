<?php

namespace App\Modules\Ads\Models;

use App\Support\Tenancy\BelongsToShop;
use App\Support\Words;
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

    /** With more than this from links a machine makes them up. What the ad account tells is never turned away. */
    public const MOST = 2000;

    protected $fillable = ['place', 'outside_id', 'name'];

    /**
     * Finds it by their number or makes it. When the ad account tells one that a person wrote down before, under the same
     * name, it is that one, or its cost would count twice.
     *
     * @param  bool  $sure  the ad account itself says the name. Anybody can write one into a link, so that one only fills a gap.
     */
    public static function known(string $place, string $outsideId, ?string $name, bool $sure = false): ?self
    {
        $name = self::named($name);
        $found = self::query()->where('place', $place)->where('outside_id', $outsideId)->first();
        if ($found === null) {
            $typed = $sure && $name !== null ? self::query()->where('place', $place)->whereNull('outside_id')->whereRaw('lower(name) = lower(?)', [$name])->limit(2)->get() : null;
            if ($typed?->count() === 1) {
                $typed[0]->update(['outside_id' => $outsideId, 'name' => $name]);

                return $typed[0];
            }
            if (! $sure && self::query()->count() >= self::MOST) {
                return null;
            }
            $found = self::query()->createOrFirst(['place' => $place, 'outside_id' => $outsideId], ['name' => $name ?? $outsideId]);
        }
        if ($name !== null && $found->name !== $name && ($sure || $found->name === $outsideId)) {
            $found->update(['name' => $name]);
        }

        return $found;
    }

    /** A name somebody can see, or none. */
    public static function named(?string $name): ?string
    {
        $name = trim(Words::clean($name ?? ''));

        return preg_match('/[^\p{C}\p{Z}\p{M}]/u', $name) === 1 ? trim(Words::cut($name, 120)) : null;
    }
}
