<?php

namespace App\Modules\Design\Jobs;

use App\Modules\Design\Wishes;
use App\Modules\Shops\Enums\Permission;
use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use App\Support\Tenancy\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** One wish from the chat. It has a line of its own, because the writer can take half a minute. */
final class WorkOnWish implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(public readonly int $shopId, public readonly int $turnId, public readonly int $memberId)
    {
        $this->onQueue('wishes');
        $this->afterCommit();
    }

    public function handle(Tenant $tenant, Wishes $wishes): void
    {
        $shop = Shop::query()->find($this->shopId);
        if ($shop === null) {
            return;
        }
        if ($shop->status === 'closed') {
            $tenant->run($shop, fn () => $wishes->fail($this->turnId, 'stopped'));

            return;
        }
        $member = $tenant->run($shop, fn () => Member::query()->with('adjustments')->find($this->memberId));
        // The right may have been taken away while the wish was waiting.
        if ($member === null || $member->user_id === null || ! $member->may(Permission::Design)) {
            $tenant->run($shop, fn () => $wishes->fail($this->turnId, 'no_right'));

            return;
        }
        $tenant->runFor($shop, $member, fn () => $wishes->work($this->turnId, $member));
    }

    /** Whatever went wrong, the seller gets the credits back and can say the next thing. */
    public function failed(?Throwable $e): void
    {
        $shop = Shop::query()->find($this->shopId);
        $shop === null || app(Tenant::class)->run($shop, fn () => app(Wishes::class)->fail($this->turnId, 'away'));
    }
}
