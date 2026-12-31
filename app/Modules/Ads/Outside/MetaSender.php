<?php

namespace App\Modules\Ads\Outside;

use App\Modules\Ads\AdFailed;
use App\Modules\Ads\Contracts\AdSender;
use App\Modules\Ads\Models\AdAccount;
use App\Modules\Ads\Sale;
use App\Support\Outgoing;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Client\Response;

/** Conversions API. Asked for: https://developers.facebook.com/documentation/ads-commerce/conversions-api */
final class MetaSender implements AdSender
{
    /** Their numbers for: key ended or wrong, no right to this pixel. */
    private const ABOUT_KEYS = [10, 102, 190];

    /** Their numbers for: try later. */
    private const BUSY = [1, 2, 4, 17, 32, 341, 613, 80000, 80004];

    public function send(AdAccount $account, Sale $sale): void
    {
        $visit = $sale->visit;
        $event = [
            'event_name' => 'Purchase', 'event_time' => $sale->at, 'event_id' => $sale->id, 'action_source' => 'website',
            'event_source_url' => $visit['page'] ?? null,
            'user_data' => array_filter([
                'client_user_agent' => $visit['agent'] ?? null, 'client_ip_address' => $visit['ip'] ?? null,
                'fbp' => $visit['fbp'] ?? null, 'fbc' => $visit['fbc'] ?? null,
                // They want the phone without the plus.
                'ph' => $sale->phone === null ? null : [hash('sha256', ltrim($sale->phone, '+'))],
                'fn' => $sale->name === null ? null : [hash('sha256', $this->firstName($sale->name))],
                'country' => $sale->phone === null ? null : [hash('sha256', 'bd')],
            ]),
            'custom_data' => [
                'currency' => 'BDT', 'value' => $sale->value, 'content_type' => 'product',
                'contents' => array_map(fn (array $one) => ['id' => $one['id'], 'quantity' => $one['quantity'], 'item_price' => $one['price']], $sale->goods),
            ],
        ];

        try {
            $answer = Outgoing::to((string) config('poshora.ads.meta'))->post("/$account->code/events", ['data' => [$event], 'access_token' => (string) $account->secret]);
        } catch (HttpClientException) {
            throw new AdFailed('away');
        }

        $body = $answer->json();
        if ($answer->successful() && is_array($body) && ($body['events_received'] ?? 0) === 1) {
            return;
        }

        throw self::why($answer);
    }

    /** What their "no" means for us. */
    public static function why(Response $answer): AdFailed
    {
        $body = $answer->json();
        $error = is_array($body) && is_array($body['error'] ?? null) ? $body['error'] : [];
        $code = is_int($error['code'] ?? null) ? $error['code'] : 0;

        return new AdFailed(match (true) {
            $answer->serverError(), $answer->status() === 429, in_array($code, self::BUSY, true) => 'away',
            $answer->status() === 401, in_array($code, self::ABOUT_KEYS, true), $code >= 200 && $code < 300,
            // "This number does not exist, or you may not see it."
            $code === 100 && ($error['error_subcode'] ?? null) === 33 => 'keys',
            $answer->clientError() => 'refused',
            default => 'away',
        });
    }

    private function firstName(string $name): string
    {
        return mb_strtolower((string) preg_replace('/[^\p{L}\p{M}]+/u', '', (string) strtok(trim($name), ' ')));
    }
}
