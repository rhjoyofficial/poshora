<?php

namespace App\Modules\Help;

use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * For how long the owner lets us look into the shop. The database sets who and until when.
 *
 * @property int $id
 * @property int $shop_id
 * @property int $hours
 * @property Carbon $until
 * @property Carbon|null $ended_at
 */
final class SupportLook extends Model
{
    use BelongsToShop;

    public $timestamps = false;

    protected $fillable = ['hours', 'ended_at'];

    protected $casts = ['hours' => 'integer', 'until' => 'datetime', 'ended_at' => 'datetime'];

    /** The one that is open now, in the shop that is open. */
    public static function current(): ?self
    {
        return self::query()->whereNull('ended_at')->where('until', '>', now())->first();
    }

    public static function isOpen(int $id): bool
    {
        return self::current()?->id === $id;
    }
}
