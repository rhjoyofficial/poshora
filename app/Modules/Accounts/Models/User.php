<?php

namespace App\Modules\Accounts\Models;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * @property int $id
 * @property string|null $name
 * @property string $phone
 * @property string|null $email
 * @property string|null $google_id
 * @property string $locale
 * @property CarbonImmutable|null $signed_out_at
 */
class User extends Authenticatable
{
    protected $fillable = ['name', 'phone', 'email', 'google_id', 'locale'];

    protected $hidden = ['remember_token', 'google_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['signed_out_at' => 'immutable_datetime'];
    }

    /** Nobody has a password here: people prove a phone or use Google. */
    public function getAuthPassword(): string
    {
        return '';
    }
}
