<?php

namespace App\Modules\AdMaking\Actions;

use App\Modules\AdMaking\AdMaker;
use App\Modules\AdMaking\Models\MadeAd;
use App\Modules\AdMaking\Models\MakerAccount;
use App\Modules\Ads\AdFailed;
use App\Modules\Ads\Models\Campaign;
use App\Modules\Catalogue\PhotoStore;
use App\Modules\Messages\OwnerSms;
use App\Modules\Shops\Models\Shop;
use Illuminate\Support\Facades\DB;

/**
 * Makes the parts one after the other and writes each number down before the next. What got no answer
 * is asked again with the same key and the same words, and gives the same part. In the end all is read back,
 * also when it was not finished: nothing of it may stand there switched on.
 */
final class BuildAd
{
    /** After this the seller is told that it did not work, and can press again. */
    private const MINUTES = 60;

    /** Minutes, longer than a job can live. */
    private const HELD = 5;

    /** Minutes between two looks at one that was not finished, and hours until nobody looks any more. */
    private const LOOK = 15;

    private const LOOKS = 24;

    /** So many SMS about one ad. */
    private const TELL = 4;

    /** Seconds by which their clock may say another end. */
    private const NEAR = 120;

    public function __construct(private readonly AdMaker $maker, private readonly PhotoStore $photos, private readonly OwnerSms $sms) {}

    public function __invoke(Shop $shop, int $id): void
    {
        $taken = MadeAd::query()->whereKey($id)->where('state', 'asked')->where('next_at', '<=', now())->toBase()
            ->update(['next_at' => now()->addMinutes(self::HELD), 'tries' => DB::raw('tries + 1')]);
        if ($taken !== 1) {
            $this->look($shop, $id);

            return;
        }
        $ad = MadeAd::query()->with('picture')->findOrFail($id);
        $account = MakerAccount::mine();
        $why = match (true) {
            $shop->status === 'closed' => 'stopped',
            $account === null, $account->state !== 'ok' || $account->code !== ($ad->frozen['account'] ?? null) => 'keys',
            $ad->asked_at?->lt(now()->subMinutes(self::MINUTES)) === true => 'away',
            $ad->picture_no === null && ($ad->picture === null || $this->photos->bytes($ad->picture->path, PhotoStore::SIZES[0]) === null) => 'picture',
            default => null,
        };
        if ($account === null || $why !== null) {
            $this->end($ad, 'failed', (string) $why);

            return;
        }

        try {
            $this->parts($ad, $account);
            $this->readBack($ad, $account, $shop);
        } catch (AdFailed $e) {
            if ($e->why === 'away') {
                $ad->update(['next_at' => now()->addMinutes(min(15, 2 ** max(0, $ad->tries - 1)))]);

                return;
            }
            // Another key may have been typed meanwhile. Then this answer says nothing about it.
            $e->why === 'keys' && MakerAccount::query()->whereKey($account->id)->where('updated_at', $account->getRawOriginal('updated_at'))->update(['state' => 'refused']);
            $this->end($ad, 'failed', $e->why === 'keys' ? 'keys' : 'refused');

            return;
        }
        Campaign::known('meta', (string) $ad->campaign_no, (string) ($ad->frozen['campaign']['name'] ?? ''), sure: true);
        $this->end($ad, 'made', null);
    }

    private function parts(MadeAd $ad, MakerAccount $account): void
    {
        $frozen = $ad->frozen ?? throw new AdFailed('refused');

        // The picture first: without it nothing is begun over there.
        if ($ad->picture_no === null) {
            $jpeg = $this->photos->jpeg((string) $ad->picture?->path) ?? throw new AdFailed('refused');
            $ad->update(['picture_no' => $this->maker->picture($account, $jpeg)]);
        }
        $ad->campaign_no ?? $ad->update(['campaign_no' => $this->maker->make($account, 'campaign', $frozen['campaign'], "$ad->once_key-campaign")]);
        $ad->set_no ?? $ad->update(['set_no' => $this->maker->make($account, 'set', $frozen['set'] + ['campaign_id' => $ad->campaign_no], "$ad->once_key-set")]);
        if ($ad->creative_no === null) {
            $story = $frozen['creative']['object_story_spec'];
            $story['link_data']['image_hash'] = $ad->picture_no;
            $ad->update(['creative_no' => $this->maker->make($account, 'creative', ['object_story_spec' => $story] + $frozen['creative'], "$ad->once_key-creative")]);
        }
        $ad->ad_no ?? $ad->update(['ad_no' => $this->maker->make($account, 'ad', $frozen['ad'] + ['adset_id' => $ad->set_no, 'creative' => ['creative_id' => $ad->creative_no]], "$ad->once_key-ad")]);
    }

    /** @throws AdFailed */
    private function readBack(MadeAd $ad, MakerAccount $account, Shop $shop): void
    {
        $this->isOff($ad, $account, $shop) || throw new AdFailed('away');
        $now = $this->maker->money($account, (string) $ad->set_no);
        $set = $ad->frozen['set'] ?? [];
        $ad->update(['differs' => $now['day'] !== ($set['daily_budget'] ?? null) || abs($now['ends'] - (int) strtotime((string) ($set['end_time'] ?? ''))) > self::NEAR]);
    }

    /**
     * Nobody has to believe that it is switched off. What is not, is switched off, and the owner hears of it
     * at once, above all when that did not work.
     *
     * @throws AdFailed when nobody could look
     */
    private function isOff(MadeAd $ad, MakerAccount $account, Shop $shop): bool
    {
        $numbers = array_values(array_filter([$ad->campaign_no, $ad->set_no, $ad->ad_no], is_string(...)));
        $on = $this->maker->on($account, $numbers);
        if ($on !== []) {
            $ad->update(['was_on' => true, 'seen_off' => false]);
            foreach ($on as $number) {
                try {
                    $this->maker->switchOff($account, $number);
                } catch (AdFailed) {
                    // The others are tried all the same: with one of them off nothing is shown.
                }
            }
            try {
                $on = $this->maker->on($account, $numbers);
            } catch (AdFailed) {
                // Then it counts as it was seen last.
            }
        }
        $tell = $on === [] ? 'off' : 'on';
        // What the owner heard last has to be true.
        if ($ad->was_on && $ad->told !== $tell && $ad->told_times < self::TELL) {
            $this->sms->send($shop, "ad_was_$tell", ['shop' => $shop->name], warning: true);
            $ad->update(['told' => $tell, 'told_times' => $ad->told_times + 1]);
        }
        $ad->update(['seen_off' => $on === []]);

        return $on === [];
    }

    /** One that was not finished: the parts that were made are looked at until they are seen switched off. */
    private function look(Shop $shop, int $id): void
    {
        $taken = MadeAd::query()->whereKey($id)->where('state', 'failed')->where('look_at', '<=', now())->toBase()->update(['look_at' => now()->addMinutes(self::LOOK)]);
        if ($taken !== 1) {
            return;
        }
        $ad = MadeAd::query()->findOrFail($id);
        if ($ad->ended_at?->lt(now()->subHours(self::LOOKS)) === true) {
            $ad->update(['look_at' => null]);

            return;
        }
        $account = MakerAccount::mine();
        // Another key may come yet, and with it somebody can look.
        if ($account === null || $account->state !== 'ok' || $account->code !== ($ad->frozen['account'] ?? null)) {
            return;
        }
        try {
            $this->isOff($ad, $account, $shop) && $ad->update(['look_at' => null]);
        } catch (AdFailed) {
            // Once more in a quarter of an hour.
        }
    }

    private function end(MadeAd $ad, string $state, ?string $why): void
    {
        $ad->update(['state' => $state, 'why' => $why, 'next_at' => null, 'ended_at' => now(), ...($state === 'failed' && $ad->campaign_no !== null ? ['seen_off' => false, 'look_at' => now()] : [])]);
    }
}
