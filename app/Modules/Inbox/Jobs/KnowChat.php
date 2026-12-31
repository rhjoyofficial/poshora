<?php

namespace App\Modules\Inbox\Jobs;

use App\Modules\Ads\AdFailed;
use App\Modules\Ads\Contracts\SpendReader;
use App\Modules\Ads\Models\Campaign;
use App\Modules\Ads\Models\SpendAccount;
use App\Modules\Inbox\Contracts\Mailbox;
use App\Modules\Inbox\InboxFailed;
use App\Modules\Inbox\Models\Chat;
use App\Modules\Shops\Models\Shop;
use App\Support\Tenancy\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Finds out what a new buyer is called and which campaign brought them. The name is nice to have; the campaign is asked for again, because orders are counted for it. */
final class KnowChat implements ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    public int $timeout = 90;

    public function __construct(public readonly int $shopId, public readonly int $chatId)
    {
        $this->onQueue('default');
    }

    public function handle(Tenant $tenant, Mailbox $mailbox, SpendReader $ads): void
    {
        $shop = Shop::query()->find($this->shopId);
        if ($shop !== null) {
            $tenant->run($shop, function () use ($mailbox, $ads): void {
                $chat = Chat::query()->with('line')->find($this->chatId);
                if ($chat !== null) {
                    $this->name($chat, $mailbox);
                    $this->campaign($chat, $ads);
                }
            });
        }
    }

    private function name(Chat $chat, Mailbox $mailbox): void
    {
        if ($chat->name !== null) {
            return;
        }
        try {
            $name = $mailbox->nameOf($chat->line, $chat->person);
        } catch (InboxFailed) {
            return;
        }
        $name === null ?: Chat::query()->whereKey($chat->id)->whereNull('name')->update(['name' => $name]);
    }

    /** The message names the ad. Only the ad account knows which campaign it belongs to. */
    private function campaign(Chat $chat, SpendReader $ads): void
    {
        $account = $chat->ad_id === null ? null : SpendAccount::query()->where('place', 'meta')->where('state', '<>', 'refused')->first();
        if ($account === null) {
            return;
        }
        try {
            $found = $ads->campaignOf($account, (string) $chat->ad_id);
        } catch (AdFailed $e) {
            $e->why !== 'away' || $this->attempts() >= $this->tries ?: $this->release([60, 600, 3600][$this->attempts() - 1] ?? 3600);

            return;
        }
        $campaign = $found === null ? null : Campaign::known('meta', $found['id'], $found['name'], true);
        $campaign === null ?: Chat::query()->whereKey($chat->id)->where('ad_id', $chat->ad_id)->update(['campaign_id' => $campaign->id]);
    }
}
