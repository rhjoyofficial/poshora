<?php

namespace App\Modules\Import\Models;

use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One time that a seller brings products from somewhere else.
 *
 * @property int $id
 * @property int $shop_id
 * @property string $source
 * @property string $place
 * @property string $state
 * @property string|null $why
 * @property bool $live
 * @property int|null $user_id
 * @property Carbon $created_at
 * @property Carbon $moved_at
 * @property Carbon|null $turn_at
 */
final class Import extends Model
{
    use BelongsToShop;

    public const MOST_ROWS = 300;

    public const ALIVE = ['reading', 'ready', 'bringing'];

    public $timestamps = false;

    protected $fillable = ['source', 'place', 'state', 'why', 'live', 'user_id', 'moved_at', 'turn_at'];

    protected $casts = ['live' => 'boolean', 'created_at' => 'datetime', 'moved_at' => 'datetime', 'turn_at' => 'datetime'];

    /** @return HasMany<ImportRow, $this> */
    public function rows(): HasMany
    {
        return $this->hasMany(ImportRow::class);
    }

    /** Goes on only if it still stands where we left it, so a stopped import stays stopped. */
    public function go(string $from, string $to, ?string $why = null): bool
    {
        return self::query()->whereKey($this->id)->where('state', $from)->update(['state' => $to, 'why' => $why, 'moved_at' => now(), 'turn_at' => null]) === 1;
    }

    /** A worker has it now. False if somebody ended it while it waited. */
    public function takeTurn(string $state): bool
    {
        return self::query()->whereKey($this->id)->where('state', $state)->update(['moved_at' => now(), 'turn_at' => now()]) === 1;
    }

    /** Back in the queue, behind the others. */
    public function waitAgain(string $state): void
    {
        self::query()->whereKey($this->id)->where('state', $state)->update(['moved_at' => now(), 'turn_at' => null]);
    }

    /** Tells that the work is alive. False if somebody ended it meanwhile. */
    public function beat(string $state): bool
    {
        return self::query()->whereKey($this->id)->where('state', $state)->update(['moved_at' => now()]) === 1;
    }
}
