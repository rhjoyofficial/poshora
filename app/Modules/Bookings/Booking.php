<?php

namespace App\Modules\Bookings;

use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Somebody asked for a table, a seat or an appointment. Nothing is settled before the shop has called.
 *
 * @property int $id
 * @property string $title what the form was called then
 * @property string $name
 * @property string $phone
 * @property string|null $day 2027-01-31
 * @property string|null $at_time 19:30:00
 * @property int|null $people
 * @property string|null $message
 * @property string $for_day
 * @property 'new'|'called'|'agreed'|'done'|'not_coming' $state
 * @property bool $wrote_again and nobody at the shop has looked at it since
 * @property list<array<string, string|int|null>> $again what the same number sent later for the same day
 * @property int $not_kept
 * @property string|null $note
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class Booking extends Model
{
    use BelongsToShop;

    public const STATES = ['new', 'called', 'agreed', 'done', 'not_coming'];

    /** So much more than one sender can send that a stranger with the number leaves room for the real one. Of more the shop sees how many. */
    public const AGAIN = 11;

    /** What two people at the shop could change at the same time. */
    public const FIELDS = ['state', 'note', 'again', 'not_kept', 'wrote_again'];

    protected $fillable = ['title', 'name', 'phone', 'day', 'at_time', 'people', 'message', 'for_day', 'state', 'wrote_again', 'again', 'not_kept', 'note'];

    protected $casts = ['people' => 'integer', 'not_kept' => 'integer', 'wrote_again' => 'boolean', 'again' => 'array', 'created_at' => 'datetime', 'updated_at' => 'datetime'];

    /** The calendar offers this day, and nothing after it is taken. */
    public static function lastDay(): string
    {
        return Carbon::now('Asia/Dhaka')->addYear()->format('Y-m-d');
    }

    /** @return Builder<self> those somebody has to look at */
    public static function waiting(): Builder
    {
        return self::query()->where(fn (Builder $query) => $query->where('state', 'new')->orWhere('wrote_again', true));
    }
}
