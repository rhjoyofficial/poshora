<?php

namespace App\Modules\Accounts\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $phone
 * @property string $kind browser, known or long
 * @property string $code_hash
 * @property int $tries
 * @property Carbon $ends_at
 * @property Carbon|null $sent_at
 * @property Carbon|null $used_at
 */
class SignInCode extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['phone', 'kind', 'code_hash', 'ends_at', 'sent_at', 'used_at', 'tries'];

    protected $casts = ['ends_at' => 'datetime', 'sent_at' => 'datetime', 'used_at' => 'datetime'];
}
