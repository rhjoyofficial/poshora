<?php

namespace App\Modules\Accounts\Actions;

use App\Modules\Accounts\Models\SignInCode;
use App\Support\Counter;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Proves that the person holds the phone. A code works once. */
final class CheckSignInCode
{
    public const MAX_TRIES = 5;

    public function __invoke(int $id, string $phone, string $code): void
    {
        // The row is locked so that many guesses sent at the same moment are
        // still counted one by one.
        $right = DB::transaction(function () use ($id, $phone, $code): bool {
            $row = SignInCode::query()->where('phone', $phone)->lockForUpdate()->find($id);

            // A long code is shared by every browser that asks, so counted tries
            // would let a stranger use it up. It has ten digits instead. Any long
            // code that is still good will do: a newer message may have come since
            // this browser asked.
            if ($row?->kind === 'long') {
                // Found and used in one step. The lock above is on the code this
                // browser asked for, which can be another row.
                return SignInCode::query()->where('phone', $phone)->where('kind', 'long')->whereNull('used_at')
                    ->where('ends_at', '>', now())->where('code_hash', SendSignInCode::hash($phone, $code))
                    ->update(['used_at' => now()]) === 1;
            }

            if ($row === null || $row->used_at !== null || $row->ends_at->isPast() || $row->tries >= self::MAX_TRIES) {
                return false;
            }

            if (! hash_equals($row->code_hash, SendSignInCode::hash($phone, $code))) {
                $row->increment('tries');

                return false;
            }

            return $row->update(['used_at' => now()]);
        });

        if (! $right) {
            Counter::hit('watch:wrong-codes', 3600);

            throw ValidationException::withMessages(['code' => __('auth.code_wrong')]);
        }
    }
}
