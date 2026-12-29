<?php

namespace App\Modules\Accounts\Actions;

use App\Modules\Accounts\Models\SignInCode;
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

            if ($row === null || $row->used_at !== null || $row->ends_at->isPast()) {
                return false;
            }

            // A long code is shared by every browser that asks, so counted tries
            // would let a stranger use it up. It has ten digits instead.
            if ($row->kind !== 'long' && $row->tries >= self::MAX_TRIES) {
                return false;
            }

            if (! hash_equals($row->code_hash, SendSignInCode::hash($phone, $code))) {
                $row->increment('tries');

                return false;
            }

            return $row->update(['used_at' => now()]);
        });

        if (! $right) {
            throw ValidationException::withMessages(['code' => __('auth.code_wrong')]);
        }
    }
}
