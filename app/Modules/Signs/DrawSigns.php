<?php

namespace App\Modules\Signs;

use App\Modules\Design\Models\Turn;
use App\Modules\Design\Wishes;
use App\Modules\Shops\Enums\Permission;
use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use App\Support\Tenancy\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

final class DrawSigns implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** Under the time after which the queue would hand it out again. */
    public int $timeout = 85;

    public function __construct(public readonly int $shopId, public readonly int $turnId, public readonly int $memberId, public readonly string $colour)
    {
        $this->onQueue('wishes');
        $this->afterCommit();
    }

    public function handle(Tenant $tenant, Wishes $wishes, Sketches $sketches): void
    {
        $shop = Shop::query()->find($this->shopId);
        if ($shop === null) {
            return;
        }
        [$member, $logo] = $tenant->run($shop, fn () => [Member::query()->with('adjustments')->find($this->memberId), Turn::query()->whereKey($this->turnId)->where('way', Subject::Logo)->exists()]);
        // The right may have been taken away while it was waiting.
        $may = $member?->user_id !== null && $member->may(Permission::Design) && (! $logo || $member->may(Permission::Settings));
        if ($shop->status === 'closed' || ! $may) {
            $tenant->run($shop, fn () => $wishes->fail($this->turnId, $shop->status === 'closed' ? 'stopped' : 'no_right'));

            return;
        }
        $tenant->runFor($shop, $member, fn () => $sketches->work($this->turnId, $member, $this->colour));
    }

    /** Whatever went wrong, the seller gets the credits back. */
    public function failed(?Throwable $e): void
    {
        $shop = Shop::query()->find($this->shopId);
        $shop === null || app(Tenant::class)->run($shop, fn () => app(Wishes::class)->fail($this->turnId, 'away'));
    }
}
