<?php

namespace App\Modules\Accounts\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * @property int $id
 * @property string|null $name
 * @property string $phone
 * @property string|null $email
 * @property string|null $google_id
 * @property string $locale
 */
class User extends Authenticatable
{
    protected $fillable = ['name', 'phone', 'email', 'google_id', 'locale'];

    protected $hidden = ['remember_token', 'google_id'];

    /** Nobody has a password here: people prove a phone or use Google. */
    public function getAuthPassword(): string
    {
        return '';
    }
}
