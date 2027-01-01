<?php

namespace App\Modules\AdMaking;

use App\Modules\AdMaking\Models\MakerAccount;
use App\Modules\Ads\AdFailed;

/** A place where ads are made. Nothing in here can switch an ad on. */
interface AdMaker
{
    /**
     * What the account says about itself.
     *
     * @return array{name: string, currency: string, open: bool, pages: list<array{id: string, name: string}>}
     *
     * @throws AdFailed
     */
    public function look(string $code, #[\SensitiveParameter] string $key): array;

    /**
     * Makes one part. Asked twice with the same key and the same body it gives the number of the first time.
     *
     * @param  'campaign'|'set'|'creative'|'ad'  $part
     * @param  array<string, mixed>  $body
     *
     * @throws AdFailed
     */
    public function make(MakerAccount $account, string $part, array $body, string $onceKey): string;

    /** @throws AdFailed */
    public function picture(MakerAccount $account, string $jpeg): string;

    /**
     * Which of these parts stand there switched on now. What was deleted there is not on.
     *
     * @param  list<string>  $numbers
     * @return list<string>
     *
     * @throws AdFailed
     */
    public function on(MakerAccount $account, array $numbers): array;

    /**
     * @return array{day: int, ends: int} the budget of a day, and the end as a time
     *
     * @throws AdFailed
     */
    public function money(MakerAccount $account, string $set): array;

    /** @throws AdFailed */
    public function switchOff(MakerAccount $account, string $number): void;
}
