<?php

namespace App\Modules\AdMaking\Models;

use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

/**
 * The seller's own ad account, with a key that may make ads in it.
 *
 * @property int $id
 * @property string $code
 * @property string $name
 * @property 'BDT'|'USD' $currency
 * @property numeric-string|null $rate what one dollar costs the shop
 * @property string $secret
 * @property string $key_end
 * @property list<array{id: string, name: string}> $pages
 * @property string|null $page_id
 * @property 'ok'|'refused' $state
 */
final class MakerAccount extends Model
{
    use BelongsToShop;

    protected $fillable = ['code', 'name', 'currency', 'rate', 'secret', 'key_end', 'pages', 'page_id', 'state'];

    protected $hidden = ['secret'];

    protected $casts = ['secret' => 'encrypted', 'pages' => 'array'];

    public static function mine(): ?self
    {
        return self::query()->first();
    }

    public function isReady(): bool
    {
        return $this->state === 'ok' && $this->page_id !== null;
    }

    /** Hundredths of the money of the account. Rounded down, so never more than the seller said. */
    public function inTheirMoney(int $poisha): int
    {
        return $this->rate === null ? $poisha : (int) bcdiv((string) $poisha, $this->rate, 0);
    }
}
