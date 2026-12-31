<?php

namespace App\Modules\Accounts\Models;

use Illuminate\Database\Eloquent\Model;

class RecoveryCode extends Model
{
    public $timestamps = false;

    protected $fillable = ['user_id', 'code_hash', 'used_at'];
}
