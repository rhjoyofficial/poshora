<?php

namespace App\Modules\Payments\Models;

use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * What a phone has read in a message of a wallet: that money came. Never the message itself.
 *
 * @property int $id
 * @property int $phone_id
 * @property value-of<PayNumber::WAYS> $how
 * @property string $trx
 * @property string $trx_key the same with one sign for those that look alike
 * @property int $came poisha
 * @property string|null $sender_end the last digits of the number it came from
 * @property Carbon $sent_at
 */
class PayText extends Model
{
    use BelongsToShop;

    public const UPDATED_AT = null;

    protected $fillable = ['phone_id', 'how', 'trx', 'came', 'sender_end', 'sent_at'];

    protected $casts = ['came' => 'integer', 'sent_at' => 'datetime'];
}
