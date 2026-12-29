<?php

namespace App\Modules\Accounts\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $phone
 * @property string $code_hash
 * @property int $tries
 * @property Carbon $ends_at
 * @property Carbon|null $used_at
 */
class SignInCode extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['phone', 'code_hash', 'ends_at', 'used_at', 'tries'];

    protected $casts = ['ends_at' => 'datetime', 'used_at' => 'datetime'];
}
