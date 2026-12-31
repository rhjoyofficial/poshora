<?php

namespace App\Modules\Catalogue\Models;

use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * @property int $id
 * @property string $name
 */
class Category extends Model
{
    use BelongsToShop;

    protected $fillable = ['name', 'position'];

    /** @phpstan-impure */
    public static function named(string $name): ?self
    {
        return self::query()->whereRaw('lower(name) = lower(?)', [$name])->first();
    }

    public static function namedOrNew(string $name): self
    {
        if (($found = self::named($name)) !== null) {
            return $found;
        }

        try {
            return DB::transaction(fn () => self::query()->create(['name' => $name]));
        } catch (QueryException $e) {
            // Somebody added the same name at this very moment.
            return self::named($name) ?? throw $e;
        }
    }
}
