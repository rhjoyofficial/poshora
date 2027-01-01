<?php

namespace App\Modules\Design\Models;

use App\Modules\Design\Design;
use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One thing that was asked for in the chat or done by hand, and the draft after it.
 *
 * @phpstan-import-type Photo from Design
 *
 * @property int $id
 * @property int $user_id
 * @property string $by_name
 * @property 'chat'|'hand'|'back'|'logo'|'ground' $way
 * @property string|null $said
 * @property Photo|null $photo
 * @property 'waiting'|'working'|'done'|'failed'|'undone' $state
 * @property list<array<string, mixed>> $answer
 * @property array<string, mixed>|null $draft
 * @property string $base
 * @property int $used
 * @property Carbon $created_at
 * @property Carbon|null $ended_at
 * @property Carbon|null $closed_at
 */
final class Turn extends Model
{
    use BelongsToShop;

    public $timestamps = false;

    protected $table = 'design_turns';

    protected $fillable = ['user_id', 'by_name', 'way', 'said', 'photo', 'state', 'answer', 'draft', 'base', 'used', 'ended_at', 'closed_at'];

    protected $casts = ['photo' => 'array', 'answer' => 'array', 'draft' => 'array', 'used' => 'integer', 'created_at' => 'datetime', 'ended_at' => 'datetime', 'closed_at' => 'datetime'];

    /** @return Builder<self> what has not gone live and was not thrown away */
    public static function open(): Builder
    {
        return self::query()->whereNull('closed_at');
    }

    /** The turn that holds the draft as it is now. */
    public static function withDraft(): ?self
    {
        return self::open()->where('state', 'done')->whereNotNull('draft')->orderByDesc('id')->first();
    }

    public static function busy(): bool
    {
        return self::query()->whereIn('state', ['waiting', 'working'])->exists();
    }
}
