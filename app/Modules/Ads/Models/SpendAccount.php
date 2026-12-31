<?php

namespace App\Modules\Ads\Models;

use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The ad account of the shop, only to read what the ads cost.
 *
 * @property int $id
 * @property string $place
 * @property string $code
 * @property string $secret
 * @property string $key_end
 * @property numeric-string $rate what one dollar costs the shop, with card fee and tax
 * @property 'new'|'ok'|'refused'|'money' $state
 * @property Carbon|null $read_at
 */
class SpendAccount extends Model
{
    use BelongsToShop;

    protected $fillable = ['place', 'code', 'secret', 'key_end', 'rate', 'state', 'read_at', 'next_at'];

    protected $hidden = ['secret'];

    protected $casts = ['secret' => 'encrypted', 'read_at' => 'datetime', 'next_at' => 'datetime'];

    /**
     * The days this account answers for.
     *
     * @return array{string, string}|null
     */
    public function tells(): ?array
    {
        if ($this->read_at === null) {
            return null;
        }
        $last = $this->read_at->copy()->setTimezone('Asia/Dhaka')->format('Y-m-d');
        $first = AdDay::query()->where('how', 'read')->whereIn('campaign_id', Campaign::query()->where('place', $this->place)->select('id'))->min('day');

        return [is_string($first) ? substr($first, 0, 10) : $last, in_array($this->state, ['new', 'ok'], true) ? '9999-12-31' : $last];
    }
}
