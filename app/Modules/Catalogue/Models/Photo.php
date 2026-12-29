<?php

namespace App\Modules\Catalogue\Models;

use App\Modules\Catalogue\PhotoStore;
use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $product_id
 * @property string $path
 * @property int $width
 * @property int $height
 * @property int $position
 */
class Photo extends Model
{
    use BelongsToShop;

    protected $table = 'product_photos';

    protected $fillable = ['product_id', 'path', 'width', 'height', 'position'];

    public function url(int $size): string
    {
        return PhotoStore::url($this->path, $size);
    }
}
