<?php

namespace App\Modules\Calls\Models;

use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A call that was recorded, after the company said so to both.
 *
 * @property int $id
 * @property int $shop_id
 * @property int $call_id
 * @property string $ref
 * @property string|null $name the file, written down before it is there
 * @property int $tries
 * @property Carbon|null $next_ask_at
 */
class CallSound extends Model
{
    use BelongsToShop;

    public const UPDATED_AT = null;

    public const MOST_TRIES = 8;

    protected $fillable = ['call_id', 'ref', 'name', 'tries', 'next_ask_at'];

    protected $casts = ['tries' => 'integer', 'next_ask_at' => 'datetime'];

    /** @return 'ready'|'waits'|'lost' */
    public function state(): string
    {
        return $this->next_ask_at !== null ? 'waits' : ($this->name !== null ? 'ready' : 'lost');
    }
}
