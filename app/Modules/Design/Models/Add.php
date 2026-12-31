<?php

namespace App\Modules\Design\Models;

use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A product or category as somebody asked for it in the chat. Nothing is saved before a yes.
 *
 * @property int $id
 * @property int $turn_id
 * @property 'product'|'category' $kind
 * @property string $name
 * @property string|null $text
 * @property string|null $category
 * @property int|null $price
 * @property int|null $offer_price
 * @property int|null $pieces
 * @property bool $with_photo
 * @property 'open'|'done'|'left' $state
 * @property int|null $product_id
 * @property Carbon $created_at
 */
final class Add extends Model
{
    use BelongsToShop;

    public $timestamps = false;

    protected $table = 'design_adds';

    protected $fillable = ['turn_id', 'kind', 'name', 'text', 'category', 'price', 'offer_price', 'pieces', 'with_photo', 'state', 'product_id'];

    protected $casts = ['price' => 'integer', 'offer_price' => 'integer', 'pieces' => 'integer', 'with_photo' => 'boolean', 'created_at' => 'datetime'];

    public function isOld(): bool
    {
        return $this->created_at->lt(now()->subMinutes(Offer::MINUTES));
    }
}
