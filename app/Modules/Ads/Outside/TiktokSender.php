<?php

namespace App\Modules\Ads\Outside;

use App\Modules\Ads\AdFailed;
use App\Modules\Ads\Contracts\AdSender;
use App\Modules\Ads\Models\AdAccount;
use App\Modules\Ads\Sale;
use App\Support\Outgoing;
use Illuminate\Http\Client\HttpClientException;

/** Events API 2.0. Asked for: https://business-api.tiktok.com/portal/docs?id=1771101303285761 */
final class TiktokSender implements AdSender
{
    public function send(AdAccount $account, Sale $sale): void
    {
        $visit = $sale->visit;
        $body = [
            'event_source' => 'web', 'event_source_id' => $account->code,
            'data' => [[
                'event' => 'Purchase', 'event_time' => $sale->at, 'event_id' => $sale->id,
                'user' => (object) array_filter([
                    'user_agent' => $visit['agent'] ?? null, 'ip' => $visit['ip'] ?? null,
                    'ttp' => $visit['ttp'] ?? null, 'ttclid' => $visit['ttclid'] ?? null,
                    // They want the phone with the plus.
                    'phone' => $sale->phone === null ? null : hash('sha256', $sale->phone),
                ]),
                'page' => ['url' => $visit['page'] ?? ''],
                'properties' => [
                    'currency' => 'BDT', 'value' => $sale->value, 'content_type' => 'product',
                    'contents' => array_map(fn (array $one) => ['content_id' => $one['id'], 'quantity' => $one['quantity'], 'price' => $one['price']], $sale->goods),
                ],
            ]],
        ];

        try {
            $answer = Outgoing::to((string) config('poshora.ads.tiktok'), ['Access-Token' => (string) $account->secret])->post('/event/track/', $body);
        } catch (HttpClientException) {
            throw new AdFailed('away');
        }

        // They say "all well" in the header, and what really happened in a number inside.
        $said = $answer->json();
        $code = is_array($said) && is_int($said['code'] ?? null) ? $said['code'] : null;
        if ($answer->successful() && $code === 0) {
            return;
        }

        throw new AdFailed(match (true) {
            $answer->status() === 401, in_array($code, [40001, 40102, 40104, 40105], true) => 'keys',
            $answer->status() === 429, $answer->serverError(), $code === null && ! $answer->clientError(), $code === 40100, $code >= 50000 => 'away',
            default => 'refused',
        });
    }
}
