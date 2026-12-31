<?php

namespace App\Modules\Leaving\Models;

use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * All data of a shop in one file.
 *
 * @property int $id
 * @property int $shop_id
 * @property int $user_id
 * @property string $state waiting, making, ready, failed or gone
 * @property string|null $name
 * @property int|null $size
 * @property int $left_out
 * @property Carbon $created_at
 * @property Carbon|null $ready_at
 */
final class Export extends Model
{
    use BelongsToShop;

    public const HOURS = 24;

    public $timestamps = false;

    protected $fillable = ['user_id', 'state', 'name', 'size', 'left_out', 'ready_at'];

    protected $casts = ['size' => 'integer', 'left_out' => 'integer', 'created_at' => 'datetime', 'ready_at' => 'datetime'];

    public function isThere(): bool
    {
        return $this->state === 'ready' && $this->ready_at?->isAfter(now()->subHours(self::HOURS)) === true;
    }

    /** When the next one may be asked for. Null: now. */
    public static function nextAt(): ?Carbon
    {
        $last = self::query()->where('state', '<>', 'failed')->where('created_at', '>', now()->subHours(self::HOURS))->orderByDesc('id')->first();

        return $last?->created_at->copy()->addHours(self::HOURS);
    }
}
