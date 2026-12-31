<?php

namespace App\Modules\Design\Models;

use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A design as it went live. It is never changed.
 *
 * @property int $id
 * @property string|null $by_name
 * @property string $sign
 * @property array<string, mixed> $design
 * @property Carbon $created_at
 */
final class Version extends Model
{
    use BelongsToShop;

    public $timestamps = false;

    protected $table = 'design_versions';

    protected $fillable = ['by_name', 'sign', 'design'];

    protected $casts = ['design' => 'array', 'created_at' => 'datetime'];
}
