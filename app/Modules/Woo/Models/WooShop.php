<?php

namespace App\Modules\Woo\Models;

use App\Modules\Woo\PracticeWoo;
use App\Support\Tenancy\BelongsToShop;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The seller's own WooCommerce shop.
 *
 * @property int $id
 * @property int $shop_id
 * @property string $address https, without a stroke at the end
 * @property 'asked'|'came'|'checks'|'on'|'stopped' $state
 * @property 'refused'|'silent'|'gone'|null $fault
 * @property string|null $word_hash
 * @property Carbon|null $word_until
 * @property array{key: string, secret: string}|null $keys
 * @property string $back_hash
 * @property Carbon $back_until
 * @property string $door
 * @property string $door_hash
 * @property string $door_secret
 * @property Carbon|null $heard_at
 * @property int|null $first_after
 * @property Carbon|null $read_until
 * @property array{after: string|null, second: string|null, skip: int, last: int, again: int, top: string|null}|null $read_mark
 * @property Carbon|null $next_at
 * @property int $fails
 * @property bool $stock_on
 * @property Carbon|null $busy_until
 * @property Carbon|null $goods_at
 * @property Carbon|null $listed_at
 * @property Carbon|null $answered_at
 */
class WooShop extends Model
{
    use BelongsToShop;

    protected $fillable = ['address', 'state', 'fault', 'word_hash', 'word_until', 'keys', 'back_hash', 'back_until', 'door', 'door_hash', 'door_secret', 'heard_at', 'first_after', 'read_until', 'read_mark', 'next_at', 'fails', 'stock_on', 'goods_at', 'listed_at', 'answered_at'];

    protected $hidden = ['word_hash', 'keys', 'back_hash', 'door', 'door_hash', 'door_secret'];

    protected $casts = ['keys' => 'encrypted:array', 'door' => 'encrypted', 'door_secret' => 'encrypted', 'word_until' => 'datetime', 'back_until' => 'datetime', 'heard_at' => 'datetime', 'first_after' => 'integer', 'read_until' => 'datetime', 'read_mark' => 'array', 'next_at' => 'datetime', 'fails' => 'integer', 'stock_on' => 'boolean', 'busy_until' => 'datetime', 'goods_at' => 'datetime', 'listed_at' => 'datetime', 'answered_at' => 'datetime'];

    /** Whether shops can be joined at all. */
    public static function isOffered(): bool
    {
        return config('poshora.woo') === 'real' || PracticeWoo::isOn();
    }

    public static function mine(): ?self
    {
        return self::query()->first();
    }

    /**
     * For next_at. The column keeps whole seconds and would round up to a moment that is still to come.
     */
    public static function now(): Expression
    {
        return DB::raw("date_trunc('second', now())");
    }

    public function doorAddress(): string
    {
        return route('woo.door', ['door' => $this->door]);
    }
}
