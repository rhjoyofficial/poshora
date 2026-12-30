<?php

namespace App\Modules\Import\Models;

use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

/**
 * One product of an import, before it is a product here.
 *
 * @phpstan-type OneKind array{option1: string, option2: string, code: string|null, price: int|null, offer: int|null, said: 'in'|'out'|'unknown', pieces: int|null, stock: int|null}
 * @phpstan-type About array{description: string, option1_name: string|null, option2_name: string|null, kinds: list<OneKind>, photos: list<string>, money: string|null, cut: bool}
 *
 * @property int $id
 * @property int $import_id
 * @property string $key
 * @property string $name
 * @property string|null $category
 * @property About $about
 * @property 'name'|'price'|'twice'|null $ask
 * @property bool $twin_ok
 * @property bool $skip
 * @property string $state
 * @property string|null $fault
 * @property int $photos_missed
 * @property int|null $product_id
 */
final class ImportRow extends Model
{
    use BelongsToShop;

    public $timestamps = false;

    protected $fillable = ['import_id', 'key', 'name', 'category', 'about', 'ask', 'twin_ok', 'skip', 'state', 'fault', 'photos_missed', 'product_id'];

    protected $casts = ['about' => 'array', 'twin_ok' => 'boolean', 'skip' => 'boolean'];
}
