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
     * How it stands there now.
     *
     * @return array{on: list<string>, day: int, ends: int} the numbers of the parts that are not switched off, the budget of a day, the end as a time
     *
     * @throws AdFailed
     */
    public function read(MakerAccount $account, string $campaign, string $set, string $ad): array;

    /** @throws AdFailed */
    public function switchOff(MakerAccount $account, string $number): void;
}
