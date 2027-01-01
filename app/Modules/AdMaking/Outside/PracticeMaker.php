<?php

namespace App\Modules\AdMaking\Outside;

use App\Modules\AdMaking\AdMaker;
use App\Modules\AdMaking\Models\MakerAccount;
use App\Modules\Ads\AdFailed;
use Illuminate\Support\Facades\Cache;

/** An ad account that exists only here. A key with "refused" or "dollar" in it behaves like that. Never on the real site. */
final class PracticeMaker implements AdMaker
{
    private const DAYS = 30;

    public function look(string $code, #[\SensitiveParameter] string $key): array
    {
        if (str_contains($key, 'refused')) {
            throw new AdFailed('keys');
        }

        return [
            'name' => 'Practice account', 'currency' => str_contains($key, 'dollar') ? 'USD' : 'BDT', 'open' => ! str_contains($key, 'closed'),
            'pages' => [['id' => '100200300', 'name' => 'Practice page'], ...(str_contains($key, 'two') ? [['id' => '100200301', 'name' => 'Second page']] : [])],
        ];
    }

    public function make(MakerAccount $account, string $part, array $body, string $onceKey): string
    {
        $about = (string) json_encode($body);
        if (str_contains($about, 'practice refused')) {
            throw new AdFailed('refused');
        }
        $number = (string) (1_000_000_000 + crc32("$account->code.$onceKey"));
        Cache::put("practice-ad.$number", $body, now()->addDays(self::DAYS));

        return $number;
    }

    public function picture(MakerAccount $account, string $jpeg): string
    {
        return md5($jpeg);
    }

    public function on(MakerAccount $account, array $numbers): array
    {
        return [];
    }

    public function money(MakerAccount $account, string $set): array
    {
        $body = Cache::get("practice-ad.$set");

        return is_array($body) ? ['day' => (int) $body['daily_budget'], 'ends' => (int) strtotime((string) $body['end_time'])] : throw new AdFailed('refused');
    }

    public function switchOff(MakerAccount $account, string $number): void {}
}
