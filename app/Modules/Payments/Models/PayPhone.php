<?php

namespace App\Modules\Payments\Models;

use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A phone that tells which money came. New ones are made by the database, with a code of the owner.
 *
 * @property int $id
 * @property string $name
 * @property Carbon|null $heard_at
 * @property Carbon|null $strange_at when a wallet last wrote something the app does not know
 * @property value-of<PayNumber::WAYS>|null $strange_how
 * @property bool|null $reads whether it may see messages, as it said last
 * @property Carbon|null $off_at
 * @property Carbon $created_at
 */
class PayPhone extends Model
{
    use BelongsToShop;

    public const UPDATED_AT = null;

    protected $fillable = ['heard_at', 'strange_at', 'strange_how', 'reads', 'off_at'];

    protected $hidden = ['key_hash'];

    protected $casts = ['heard_at' => 'datetime', 'strange_at' => 'datetime', 'reads' => 'boolean', 'off_at' => 'datetime', 'created_at' => 'datetime'];

    /** @return Builder<self> */
    public static function working(): Builder
    {
        return self::query()->whereNull('off_at');
    }
}
