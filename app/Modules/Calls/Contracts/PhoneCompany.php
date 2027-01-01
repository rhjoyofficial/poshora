<?php

namespace App\Modules\Calls\Contracts;

use App\Modules\Calls\CallFailed;
use App\Modules\Calls\Told;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** A company with a licence that has the number of the shop. Each of their own ways stays behind this. */
interface PhoneCompany
{
    /** False as long as there is no company. Then shops see nothing of calls. */
    public function isThere(): bool;

    /**
     * Rings the phone of the shop first and then the buyer. Both see the number of the shop.
     * With record, both hear first that the call is recorded. Without that notice nothing may be recorded.
     *
     * @throws CallFailed
     */
    public function start(string $key, string $line, string $first, string $then, int $minutes, bool $record): void;

    /**
     * How a call stands there. Null when they surely do not know it.
     *
     * @throws CallFailed
     */
    public function look(string $key): ?Told;

    /** Reads what came to our door. Null when it is not from them, or nothing that we need. */
    public function hear(Request $request): ?Told;

    /**
     * Answers the question whom to ring. With nobody, the caller hears that nobody is there.
     *
     * @param  list<string>  $phones
     */
    public function answer(array $phones, int $minutes, bool $record): JsonResponse;

    /**
     * A recording, by what they call it. Null while it is not ready. It must come from their own address only, and be no bigger than SoundStore::MOST_BYTES.
     *
     * @throws CallFailed
     */
    public function sound(string $ref): ?string;
}
