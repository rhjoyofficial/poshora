<?php

namespace App\Modules\Calls\Outside;

use App\Modules\Calls\CallFailed;
use App\Modules\Calls\Contracts\PhoneCompany;
use App\Modules\Calls\Told;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** There is no telephone company yet. */
final class NoPhones implements PhoneCompany
{
    public function isThere(): bool
    {
        return false;
    }

    public function start(string $key, string $line, string $first, string $then, int $minutes, bool $record): void
    {
        throw new CallFailed(true, 'there is none');
    }

    public function look(string $key): ?Told
    {
        throw new CallFailed(false, 'there is none');
    }

    public function hear(Request $request): ?Told
    {
        return null;
    }

    public function answer(array $phones, int $minutes, bool $record): JsonResponse
    {
        return response()->json(status: 404);
    }

    public function sound(string $ref): ?string
    {
        throw new CallFailed(false, 'there is none');
    }
}
