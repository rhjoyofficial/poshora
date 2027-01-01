<?php

namespace App\Modules\News;

use App\Modules\Shopfront\Picture;
use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $title
 * @property string $text
 * @property string|null $photo
 * @property int|null $photo_width
 * @property int|null $photo_height
 * @property string $for_day
 * @property bool $live
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class Post extends Model
{
    use BelongsToShop;

    public const LONG = ['title' => 120, 'text' => 20_000];

    /** So many one site may have. */
    public const MOST = 2_000;

    /** What two people at the shop could change at the same time. */
    public const FIELDS = ['title', 'text', 'photo', 'for_day', 'live'];

    protected $fillable = ['title', 'text', 'photo', 'photo_width', 'photo_height', 'for_day', 'live'];

    protected $casts = ['live' => 'boolean', 'photo_width' => 'integer', 'photo_height' => 'integer', 'created_at' => 'datetime', 'updated_at' => 'datetime'];

    /** @return Builder<self> what visitors see today, the newest first */
    public static function shown(): Builder
    {
        return self::query()->where('live', true)->where('for_day', '<=', self::today())->orderByDesc('for_day')->orderByDesc('id');
    }

    public static function today(): string
    {
        return Carbon::now('Asia/Dhaka')->format('Y-m-d');
    }

    public function picture(): ?Picture
    {
        return $this->photo === null ? null : Picture::of($this->photo, (int) $this->photo_width, (int) $this->photo_height);
    }

    public function day(): Carbon
    {
        return Carbon::createFromFormat('!Y-m-d', $this->for_day, 'Asia/Dhaka') ?? Carbon::now('Asia/Dhaka');
    }

    /** The beginning of the text, for a list. */
    public function begins(): string
    {
        return str($this->text)->squish()->limit(160)->toString();
    }
}
