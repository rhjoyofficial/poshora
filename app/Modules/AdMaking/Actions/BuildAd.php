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
 * is asked again with the same key and the same words, and gives the same part. In the end all is read back.
 */
final class BuildAd
{
    /** After this the seller is told that it did not work, and can press again. */
    private const MINUTES = 60;

    /** Minutes, longer than a job can live. */
    private const HELD = 5;

    /** Seconds by which their clock may say another end. */
    private const NEAR = 120;

    public function __construct(private readonly AdMaker $maker, private readonly PhotoStore $photos, private readonly OwnerSms $sms) {}

    public function __invoke(Shop $shop, int $id): void
    {
        $taken = MadeAd::query()->whereKey($id)->where('state', 'asked')->where('next_at', '<=', now())->toBase()
            ->update(['next_at' => now()->addMinutes(self::HELD), 'tries' => DB::raw('tries + 1')]);
        if ($taken !== 1) {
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

    /** Nobody has to believe that it is switched off. */
    private function readBack(MadeAd $ad, MakerAccount $account, Shop $shop): void
    {
        $read = fn (): array => $this->maker->read($account, (string) $ad->campaign_no, (string) $ad->set_no, (string) $ad->ad_no);
        $now = $read();
        if ($now['on'] !== []) {
            $told = $ad->was_on;
            $ad->update(['was_on' => true]);
            foreach ($now['on'] as $number) {
                $this->maker->switchOff($account, $number);
            }
            $told || $this->sms->send($shop, 'ad_was_on', ['shop' => $shop->name]);
            $now = $read();
            $now['on'] === [] || throw new AdFailed('away');
        }
        $set = $ad->frozen['set'] ?? [];
        $ad->update(['differs' => $now['day'] !== ($set['daily_budget'] ?? null) || abs($now['ends'] - (int) strtotime((string) ($set['end_time'] ?? ''))) > self::NEAR]);
    }

    private function end(MadeAd $ad, string $state, ?string $why): void
    {
        $ad->update(['state' => $state, 'why' => $why, 'next_at' => null, 'ended_at' => now()]);
    }
}
