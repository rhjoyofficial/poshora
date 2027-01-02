<?php

namespace App\Modules\Payouts;

use App\Modules\Payouts\Models\Payout;
use Illuminate\Support\Carbon;

/** What each courier has to give today, and since when. */
final class Dues
{
    public function __construct(private readonly Books $books) {}

    /**
     * @return list<array{courier: string, label: string, owed: int, parcels: int, take_off: int, unsaid: int, oldest: int|null, late: int}>
     *                                                                                                                                       take_off: charges of parcels that came back, which they will keep from the next payment. unsaid: parcels whose charge nobody
     *                                                                                                                                       has said. oldest: days since the first delivery that is not paid. late: money that waits longer than a week
     */
    public function all(): array
    {
        $by = [];
        foreach ($this->books->untouched() as $sum) {
            $courier = mb_strtolower($sum['courier']);
            $by[$courier] = [...$sum, 'courier' => $courier, 'label' => Payout::named($sum['courier'])];
            unset($by[$courier]['rows']);
        }
        $touched = [];
        foreach ($this->books->touched() as $one) {
            $touched[mb_strtolower($one->courier)][] = $one;
        }
        foreach ($touched as $courier => $some) {
            $row = $by[$courier] ?? ['courier' => (string) $courier, 'label' => Payout::named($some[0]->courier), 'owed' => 0, 'parcels' => 0, 'take_off' => 0, 'unsaid' => 0, 'oldest' => null, 'late' => 0];
            foreach ($some as $one) {
                $owed = $one->owed();
                $row['owed'] += $owed;
                $row['take_off'] += $one->refused ? -$owed : 0;
                $row['unsaid'] += $one->agreed === null && $one->lines === 0 ? 1 : 0;
                if ($one->reached && $owed > 0) {
                    $days = self::days($one);
                    $row['parcels']++;
                    $row['oldest'] = max($row['oldest'] ?? 0, $days);
                    $row['late'] += $days > 7 ? $owed : 0;
                }
            }
            $by[$courier] = $row;
        }
        $rows = array_values($by);
        usort($rows, fn (array $a, array $b) => $b['owed'] <=> $a['owed']);

        return $rows;
    }

    public static function days(Known $one): int
    {
        $day = fn (Carbon $at) => $at->clone()->setTimezone('Asia/Dhaka')->startOfDay();

        return $one->deliveredAt === null ? 0 : (int) $day($one->deliveredAt)->diffInDays($day(now()));
    }
}
