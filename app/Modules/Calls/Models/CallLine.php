<?php

namespace App\Modules\Calls\Models;

use App\Modules\Accounts\Models\User;
use App\Modules\Calls\Contracts\PhoneCompany;
use App\Modules\Shops\Enums\Permission;
use App\Modules\Shops\Models\Member;
use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

/**
 * The number of the shop.
 *
 * @property int $id
 * @property int $shop_id
 * @property string $number
 * @property list<int> $ring whom to ring, by seat
 * @property bool $record
 */
class CallLine extends Model
{
    use BelongsToShop;

    public const MOST_TO_RING = 3;

    protected $fillable = ['number', 'ring', 'record'];

    protected $casts = ['ring' => 'array', 'record' => 'boolean'];

    public static function mine(): ?self
    {
        return self::query()->first();
    }

    /** Null also when we have no telephone company. */
    public static function live(): ?self
    {
        return app(PhoneCompany::class)->isThere() ? self::mine() : null;
    }

    /**
     * Those who are still here and still do orders, in the order the shop wants. A phone is always the one a person signs in with.
     *
     * @return list<array{user: int, phone: string}>
     */
    public function toRing(): array
    {
        $seats = Member::query()->with('adjustments')->whereIn('id', $this->ring)->whereNotNull('user_id')->get()->keyBy('id');
        $phones = User::query()->whereIn('id', $seats->pluck('user_id'))->pluck('phone', 'id');
        $ring = [];
        foreach ($this->ring as $id) {
            $seat = $seats->get($id);
            $phone = $phones->get($seat?->user_id);
            if ($seat?->user_id !== null && $seat->may(Permission::Orders) && is_string($phone)) {
                $ring[] = ['user' => $seat->user_id, 'phone' => $phone];
            }
        }

        return $ring;
    }
}
