<?php

namespace App\Modules\Domains\Models;

use App\Support\Tenancy\BelongsToShop;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * A shop's own domain. A shop has one at most.
 *
 * @property int $id
 * @property int $shop_id
 * @property string $host
 * @property string|null $bare
 * @property string $state
 * @property string|null $reason
 * @property string|null $outside_id
 * @property bool $went_outside we asked to open it outside, also if no id was saved
 * @property array{cname?: string|null, hidden?: bool, bare?: list<string>, certificate?: bool, trouble?: bool}|null $found
 * @property int $misses
 * @property Carbon|null $missed_at
 * @property Carbon $started_at
 * @property Carbon|null $next_check_at
 * @property Carbon|null $checked_at
 */
class Domain extends Model
{
    use BelongsToShop;

    protected $table = 'shop_domains';

    /**
     * One at a time for each name, in all shops together. A name can move from
     * one shop to another, so opening and closing it outside must take turns.
     */
    public static function turn(string $host): Lock
    {
        return Cache::lock("domain:$host", 60);
    }

    protected $fillable = [
        'host', 'bare', 'state', 'reason', 'outside_id', 'went_outside', 'found', 'misses',
        'missed_at', 'started_at', 'next_check_at', 'checked_at', 'live_at',
    ];

    protected $casts = [
        'found' => 'array', 'went_outside' => 'boolean', 'started_at' => 'datetime', 'next_check_at' => 'datetime',
        'checked_at' => 'datetime', 'live_at' => 'datetime', 'missed_at' => 'datetime',
    ];
}
