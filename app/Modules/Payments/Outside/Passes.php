<?php

namespace App\Modules\Payments\Outside;

use App\Modules\Payments\PayFailed;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Keeps the pass to a merchant account. bKash gives two in an hour and answers a
 * third question by shutting the door for an hour, for every buyer of the shop.
 * So the count is kept in the database and not in a cache that somebody empties.
 */
final class Passes
{
    /** A pass that ends in a moment is no use for a call that takes half a minute. */
    private const SPARE = 300;

    /**
     * @param  Closure(): array{pass: string, lasts: int}  $ask
     *
     * @throws PayFailed
     */
    public function get(string $door, Closure $ask): string
    {
        $kept = $this->kept(DB::table('pay_passes')->where('door', $door)->first());
        if ($kept !== null) {
            return $kept;
        }

        DB::table('pay_passes')->insertOrIgnore(['door' => $door]);
        // A failure is carried out of the transaction by hand, because the count has to stay.
        $got = DB::transaction(function () use ($door, $ask): string|PayFailed {
            $row = DB::table('pay_passes')->where('door', $door)->lockForUpdate()->first();
            // Somebody else may have got one while we stood in line.
            $kept = $this->kept($row);
            if ($kept !== null) {
                return $kept;
            }
            if ($row?->asked_before !== null && Carbon::parse($row->asked_before)->gt(now()->subHour())) {
                return new PayFailed('busy');
            }
            DB::table('pay_passes')->where('door', $door)->update(['asked_before' => $row?->asked_at, 'asked_at' => now()]);

            try {
                $new = $ask();
            } catch (PayFailed $e) {
                return $e;
            }
            DB::table('pay_passes')->where('door', $door)->update(['pass' => Crypt::encryptString($new['pass']), 'ends_at' => now()->addSeconds($new['lasts'])]);

            return $new['pass'];
        });

        return $got instanceof PayFailed ? throw $got : $got;
    }

    /** They did not take this one any more. */
    public function forget(string $door, #[\SensitiveParameter] string $pass): void
    {
        $row = DB::table('pay_passes')->where('door', $door)->first();

        // A newer one stays.
        if ($row !== null && $this->kept($row) === $pass) {
            DB::table('pay_passes')->where('door', $door)->where('pass', $row->pass)->update(['pass' => null, 'ends_at' => null]);
        }
    }

    private function kept(?object $row): ?string
    {
        $fresh = isset($row->pass, $row->ends_at) && Carbon::parse((string) $row->ends_at)->gt(now()->addSeconds(self::SPARE));

        return $fresh ? Crypt::decryptString((string) $row->pass) : null;
    }
}
