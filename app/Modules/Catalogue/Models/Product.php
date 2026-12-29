<?php

namespace App\Modules\Catalogue\Models;

use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int|null $category_id
 * @property string $name
 * @property string|null $description
 * @property string $status
 * @property string|null $option1_name
 * @property string|null $option2_name
 * @property int $version
 * @property-read Collection<int, Variant> $variants
 * @property-read Collection<int, Photo> $photos
 * @property-read Category|null $category
 */
class Product extends Model
{
    use BelongsToShop;

    protected $fillable = ['category_id', 'name', 'description', 'status', 'option1_name', 'option2_name'];

    protected $casts = ['version' => 'integer'];

    /** @return HasMany<Variant, $this> the ones in use */
    public function variants(): HasMany
    {
        return $this->hasMany(Variant::class)->where('active', true)->orderBy('position')->orderBy('id');
    }

    /** @return HasMany<Photo, $this> */
    public function photos(): HasMany
    {
        return $this->hasMany(Photo::class)->orderBy('position')->orderBy('id');
    }

    /** @return BelongsTo<Category, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }
}
