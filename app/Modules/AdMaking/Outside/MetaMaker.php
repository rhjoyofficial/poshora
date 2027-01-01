<?php

namespace App\Modules\AdMaking\Outside;

use App\Modules\AdMaking\AdMaker;
use App\Modules\AdMaking\Models\MakerAccount;
use App\Modules\Ads\AdFailed;
use App\Modules\Ads\Outside\MetaSender;
use App\Support\Outgoing;
use App\Support\Words;
use Illuminate\Http\Client\HttpClientException;

/**
 * Marketing API. Asked for: https://developers.facebook.com/documentation/ads-commerce/marketing-api/get-started/basic-ad-creation
 * and https://developers.facebook.com/documentation/ads-commerce/marketing-api/idempotent-requests
 */
final class MetaMaker implements AdMaker
{
    private const EDGES = ['campaign' => 'campaigns', 'set' => 'adsets', 'creative' => 'adcreatives', 'ad' => 'ads'];

    /** Active, or a bill is late but they still show ads. */
    private const OPEN = [1, 9];

    private const PAGES = 50;

    /** Everything else counts as switched on, also a word that is new to us. */
    private const OFF = ['PAUSED', 'DELETED', 'ARCHIVED'];

    public function look(string $code, #[\SensitiveParameter] string $key): array
    {
        $about = $this->ask('get', $key, "/act_$code", ['fields' => 'name,currency,account_status']);
        $listed = $this->ask('get', $key, "/act_$code/promote_pages", ['fields' => 'id,name', 'limit' => self::PAGES]);
        $pages = [];
        foreach (is_array($listed['data'] ?? null) ? $listed['data'] : [] as $one) {
            $id = is_array($one) ? ($one['id'] ?? null) : null;
            if (is_string($id) && preg_match('/^\d{5,30}$/D', $id) === 1) {
                $pages[] = ['id' => $id, 'name' => $this->name($one['name'] ?? null, $id)];
            }
        }

        return [
            'name' => $this->name($about['name'] ?? null, $code), 'currency' => is_string($about['currency'] ?? null) ? $about['currency'] : '',
            'open' => in_array($about['account_status'] ?? null, self::OPEN, true), 'pages' => array_slice($pages, 0, self::PAGES),
        ];
    }

    public function make(MakerAccount $account, string $part, array $body, string $onceKey): string
    {
        $answer = $this->ask('post', $account->secret, "/act_$account->code/".self::EDGES[$part], $body, ['X-Client-Idempotent-Key' => $onceKey]);
        $id = $answer['id'] ?? null;

        // It may have been made all the same, so this is asked again with the same key.
        return is_string($id) && preg_match('/^\d{5,30}$/D', $id) === 1 ? $id : throw new AdFailed('away');
    }

    public function picture(MakerAccount $account, string $jpeg): string
    {
        $answer = $this->ask('post', $account->secret, "/act_$account->code/adimages", ['bytes' => base64_encode($jpeg)]);
        $first = is_array($answer['images'] ?? null) ? reset($answer['images']) : null;
        $hash = is_array($first) ? ($first['hash'] ?? null) : null;

        return is_string($hash) && preg_match('/^[0-9a-f]{16,64}$/D', $hash) === 1 ? $hash : throw new AdFailed('away');
    }

    public function on(MakerAccount $account, array $numbers): array
    {
        $parts = $this->ask('get', $account->secret, '/', ['ids' => implode(',', $numbers), 'fields' => 'id,status']);
        $on = [];
        foreach ($numbers as $number) {
            $status = is_array($parts[$number] ?? null) ? ($parts[$number]['status'] ?? null) : null;
            is_string($status) || throw new AdFailed('away');
            in_array($status, self::OFF, true) || $on[] = $number;
        }

        return $on;
    }

    public function money(MakerAccount $account, string $set): array
    {
        $money = $this->ask('get', $account->secret, "/$set", ['fields' => 'daily_budget,end_time']);

        return ['day' => is_numeric($money['daily_budget'] ?? null) ? (int) $money['daily_budget'] : 0, 'ends' => is_string($money['end_time'] ?? null) ? (int) strtotime($money['end_time']) : 0];
    }

    public function switchOff(MakerAccount $account, string $number): void
    {
        $this->ask('post', $account->secret, "/$number", ['status' => 'PAUSED']);
    }

    /**
     * @param  'get'|'post'  $how
     * @param  array<string, mixed>  $with
     * @param  array<string, string>  $headers
     * @return array<array-key, mixed>
     */
    private function ask(string $how, #[\SensitiveParameter] string $key, string $path, array $with, array $headers = []): array
    {
        try {
            $answer = Outgoing::to((string) config('poshora.ads.meta'), ['Authorization' => "Bearer $key"] + $headers)->{$how}($path, $with);
        } catch (HttpClientException) {
            throw new AdFailed('away');
        }
        $body = $answer->json();
        if ($answer->successful() && is_array($body) && ! isset($body['error'])) {
            return $body;
        }

        throw is_array($body) && ($body['error']['is_transient'] ?? false) === true ? new AdFailed('away') : MetaSender::why($answer);
    }

    private function name(mixed $name, string $else): string
    {
        $clean = is_string($name) ? trim(Words::cut(Words::clean($name), 120)) : '';

        return $clean === '' ? $else : $clean;
    }
}
