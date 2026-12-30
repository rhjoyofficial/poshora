<?php

namespace App\Modules\Messages\Models;

use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $news
 * @property string $text
 */
class MessageText extends Model
{
    use BelongsToShop;

    protected $fillable = ['news', 'text'];
}
