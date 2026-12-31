<?php

namespace Tests\Feature;

use App\Modules\Design\Credits;
use App\Modules\Design\Drafts;
use App\Modules\Design\Models\Turn;
use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use App\Support\Tenancy\Tenant;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Wishes whose worker was switched off. The website may not change when a wish was
 * written, so this test works with the rights of the owner of the tables.
 */
final class OldWishesTest extends TestCase
{
    /** @var list<string> */
    protected array $connectionsToTransact = ['owner'];

    public function createApplication(): Application
    {
        $app = parent::createApplication();
        $app['config']->set('database.default', 'owner');

        return $app;
    }

    private function waiting(Shop $shop, int $minutes): Turn
    {
        app(Tenant::class)->enter($shop);
        $member = Member::query()->where('shop_id', $shop->id)->firstOrFail();
        $turn = Turn::query()->create(['user_id' => $member->user_id, 'by_name' => 'Sabrina', 'way' => 'chat', 'said' => 'green', 'state' => 'waiting', 'base' => app(Drafts::class)->base()]);
        app(Credits::class)->hold($turn->id, 6);
        DB::table('design_turns')->where('id', $turn->id)->update(['created_at' => now()->subMinutes($minutes)]);

        return $turn;
    }

    public function test_the_clock_gives_an_old_wish_up_and_its_credits_back(): void
    {
        $user = $this->person();
        app(Tenant::class)->actAs($user->id);
        [$old, $new] = [$this->shop($user), $this->shop($user, 'other')];
        $given = $this->waiting($old, 6);
        $kept = $this->waiting($new, 4);

        app(Tenant::class)->forget();
        DB::select('select wake_designs()');
        DB::select('select wake_designs()');

        app(Tenant::class)->enter($old);
        $this->assertSame(['failed', [['say' => 'failed.away']], 300], [$given->refresh()->state, $given->answer, app(Credits::class)->balance()]);
        app(Tenant::class)->enter($new);
        $this->assertSame(['waiting', 294], [$kept->refresh()->state, app(Credits::class)->balance()]);
    }
}
