<?php

namespace App\Modules\Accounts\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $user_id
 * @property string $secret
 * @property int $last_step
 * @property CarbonImmutable|null $confirmed_at
 * @property CarbonImmutable|null $lost_at
 */
class UserKey extends Model
{
    protected $primaryKey = 'user_id';

    public $incrementing = false;

    public $timestamps = false;

    protected $fillable = ['user_id', 'secret', 'last_step', 'confirmed_at', 'lost_at'];

    protected $hidden = ['secret'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['secret' => 'encrypted', 'last_step' => 'integer', 'confirmed_at' => 'immutable_datetime', 'lost_at' => 'immutable_datetime'];
    }
}
