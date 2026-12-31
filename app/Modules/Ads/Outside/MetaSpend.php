<?php

namespace App\Modules\Ads\Outside;

use App\Modules\Ads\AdFailed;
use App\Modules\Ads\Contracts\SpendReader;
use App\Modules\Ads\Models\SpendAccount;
use App\Support\Outgoing;
use Illuminate\Http\Client\HttpClientException;

/** Ads Insights API. Asked for: https://developers.facebook.com/documentation/ads-commerce/marketing-api/insights */
final class MetaSpend implements SpendReader
{
    private const PAGES = 40;

    public function read(SpendAccount $account, string $from, string $to): array
    {
        $rows = [];
        $after = null;
        for ($page = 0; $page < self::PAGES; $page++) {
            try {
                $answer = Outgoing::to((string) config('poshora.ads.meta'), ['Authorization' => "Bearer $account->secret"])->get("/act_$account->code/insights", array_filter([
                    'level' => 'campaign', 'time_increment' => 1, 'fields' => 'campaign_id,campaign_name,spend,account_currency',
                    'time_range' => (string) json_encode(['since' => $from, 'until' => $to]), 'limit' => 200, 'after' => $after,
                ], fn ($value) => $value !== null));
            } catch (HttpClientException) {
                throw new AdFailed('away');
            }
            $body = $answer->json();
            if (! $answer->successful() || ! is_array($body) || ! is_array($body['data'] ?? null)) {
                throw MetaSender::why($answer);
            }
            foreach ($body['data'] as $row) {
                $rows[] = $this->row($row);
            }
            // Only the mark for the next page, never the address they send along.
            $next = $body['paging']['cursors']['after'] ?? null;
            if (! isset($body['paging']['next']) || ! is_string($next) || strlen($next) > 500) {
                return $rows;
            }
            $after = $next;
        }

        throw new AdFailed('refused');
    }

    public function campaignOf(SpendAccount $account, string $ad): ?array
    {
        try {
            $answer = Outgoing::to((string) config('poshora.ads.meta'), ['Authorization' => "Bearer $account->secret"])->get("/$ad", ['fields' => 'account_id,campaign{id,name}']);
        } catch (HttpClientException) {
            throw new AdFailed('away');
        }
        $body = $answer->json();
        if (! $answer->successful() || ! is_array($body)) {
            throw MetaSender::why($answer);
        }
        $campaign = is_array($body['campaign'] ?? null) ? $body['campaign'] : [];
        [$id, $name] = [$campaign['id'] ?? null, $campaign['name'] ?? null];

        return ($body['account_id'] ?? null) === $account->code && is_string($id) && preg_match('/^\d{5,30}$/D', $id) === 1 ? ['id' => $id, 'name' => is_string($name) ? $name : ''] : null;
    }

    /** @return array{id: string, name: string, day: string, spend: string, currency: string} */
    private function row(mixed $row): array
    {
        $say = fn (string $name): string => is_array($row) && is_scalar($row[$name] ?? null) ? (string) $row[$name] : '';
        [$id, $day, $spend, $currency] = [$say('campaign_id'), $say('date_start'), $say('spend'), $say('account_currency')];
        if (preg_match('/^\d{5,30}$/D', $id) !== 1 || preg_match('/^\d{4}-\d\d-\d\d$/D', $day) !== 1 || ! is_numeric($spend) || preg_match('/^\d{1,11}(\.\d{1,2})?$/D', $spend) !== 1 || preg_match('/^[A-Z]{3}$/D', $currency) !== 1) {
            // Guessing at money would be worse than none.
            throw new AdFailed('refused');
        }

        return ['id' => $id, 'name' => $say('campaign_name'), 'day' => $day, 'spend' => bcadd($spend, '0', 2), 'currency' => $currency];
    }
}
