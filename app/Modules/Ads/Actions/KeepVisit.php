<?php

namespace App\Modules\Ads\Actions;

use App\Modules\Ads\AdsOnPage;
use App\Modules\Ads\Models\AdAccount;
use App\Modules\Ads\Models\AdEvent;
use App\Modules\Orders\Models\Order;
use App\Modules\Shopfront\Models\ShopFront;
use App\Support\Hosts;
use Illuminate\Http\Request;

/**
 * Keeps, beside a new order, what the ad accounts need to find the ad it came from.
 * It is sent later by the queue, so an order never waits for an ad company.
 */
final class KeepVisit
{
    private const SIGNS = [
        'fbp' => ['_fbp', '/^fb\.\d\.\d{10,16}\.\d{1,20}$/D'],
        'fbc' => ['_fbc', '/^fb\.\d\.\d{10,16}\.[\w-]{1,500}$/D'],
        'ttp' => ['_ttp', '/^[\w.-]{1,100}$/D'],
        'ttclid' => [AdsOnPage::CLICK, AdsOnPage::CLICK_SHAPE],
    ];

    public function __invoke(Order $order, ShopFront $front, Request $request): void
    {
        $agent = mb_substr(mb_scrub((string) $request->userAgent()), 0, 400);
        if (AdsOnPage::unwanted($request) || $agent === '') {
            return;
        }

        $visit = ['page' => Hosts::url($request->getHost(), '/checkout'), 'agent' => $agent];
        foreach (self::SIGNS as $name => [$cookie, $shape]) {
            $value = $request->cookies->get($cookie);
            if (is_string($value) && preg_match($shape, $value) === 1) {
                $visit[$name] = $value;
            }
        }
        if ($front->ads_match) {
            // Kept with the order: this buyer was told about it.
            $visit += ['match' => 'yes', 'ip' => (string) $request->ip()];
        }

        foreach (AdAccount::query()->whereNotNull('secret')->pluck('place') as $place) {
            AdEvent::query()->create(['order_id' => $order->id, 'place' => $place, 'wait_confirm' => $front->ads_count_on === 'confirmed', 'visit' => $visit]);
        }
    }
}
