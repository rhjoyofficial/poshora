<?php

namespace App\Modules\Catalogue\Models;

use App\Modules\Bin\GoesToBin;
use App\Modules\Catalogue\Claims;
use App\Modules\Orders\Models\Tag;
use App\Support\Tenancy\BelongsToShop;
use App\Support\Tenancy\Tenant;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int|null $category_id
 * @property string $name
 * @property string|null $description
 * @property string $status
 * @property string|null $option1_name
 * @property string|null $option2_name
 * @property int $version
 * @property Carbon|null $first_live_at
 * @property list<string> $papers
 * @property Carbon|null $binned_at
 * @property-read Collection<int, Variant> $variants
 * @property-read Collection<int, Photo> $photos
 * @property-read Category|null $category
 * @property-read Collection<int, Tag> $tags
 */
class Product extends Model
{
    use BelongsToShop, GoesToBin;

    protected $fillable = ['category_id', 'name', 'description', 'status', 'option1_name', 'option2_name', 'papers'];

    protected $casts = ['version' => 'integer', 'papers' => 'array', 'first_live_at' => 'datetime'];

    /** @return list<string> what stands in the shop and has no proof yet */
    public function openClaims(): array
    {
        $texts = $this->variants->flatMap(fn (Variant $v) => [$v->option1, $v->option2])->unique()->values()->all();

        return Claims::flat(array_diff_key(Claims::in($this->name, $this->description, $this->category?->name, $this->option1_name, $this->option2_name, ...$texts), array_flip($this->papers ?? [])));
    }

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

    /** @return BelongsToMany<Tag, $this> */
    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class, 'product_tags')->withPivotValue('shop_id', app(Tenant::class)->requireShopId())->orderByRaw('lower(tags.name)');
    }

    /** @return BelongsTo<Category, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }
}
