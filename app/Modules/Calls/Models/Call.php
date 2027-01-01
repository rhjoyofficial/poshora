<?php

namespace App\Modules\Calls\Models;

use App\Modules\Accounts\Models\User;
use App\Modules\Orders\Models\Order;
use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * One telephone call, made or come in.
 *
 * @property int $id
 * @property int $shop_id
 * @property string $key
 * @property 'in'|'out' $way
 * @property string|null $phone
 * @property int|null $order_id
 * @property int|null $user_id
 * @property 'starting'|'ringing'|'talking'|'done'|'missed'|'failed'|'unsure' $state
 * @property int $minutes the longest it may last
 * @property int $seconds
 * @property bool $record
 * @property bool $sound_gone there was a recording and it was deleted
 * @property bool $rang
 * @property string|null $note
 * @property Carbon|null $seen_at
 * @property Carbon $created_at
 * @property Carbon|null $ended_at
 * @property-read Order|null $order
 * @property-read User|null $user
 * @property-read CallSound|null $sound
 */
class Call extends Model
{
    use BelongsToShop;

    public const UPDATED_AT = null;

    /** The longest call, in minutes. So much is held. */
    public const MOST = 15;

    /** More seconds than a day has are a mistake of whoever tells them. */
    private const A_DAY = 86400;

    protected $fillable = ['key', 'way', 'phone', 'order_id', 'user_id', 'record', 'note', 'seen_at', 'ask_at'];

    protected $casts = ['record' => 'boolean', 'sound_gone' => 'boolean', 'rang' => 'boolean', 'minutes' => 'integer', 'seconds' => 'integer', 'seen_at' => 'datetime', 'created_at' => 'datetime', 'ended_at' => 'datetime', 'ask_at' => 'datetime'];

    /** @return Builder<self> somebody called, nobody took it, and nobody has looked after it */
    public static function missed(): Builder
    {
        return self::query()->where('way', 'in')->where('state', 'missed')->whereNull('seen_at');
    }

    /** How many people wait to be called back. All who hide their number count as one. */
    public static function waiting(): int
    {
        return self::missed()->toBase()->distinct()->count(DB::raw("coalesce(phone, '')"));
    }

    /** True when this was news. */
    public function become(string $state, int $seconds = 0): bool
    {
        return (bool) DB::scalar('select move_call(?, ?, ?)', [$this->id, $state, max(0, min($seconds, self::A_DAY))]);
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return HasOne<CallSound, $this> */
    public function sound(): HasOne
    {
        return $this->hasOne(CallSound::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
