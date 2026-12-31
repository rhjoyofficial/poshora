<?php

namespace Tests\Feature;

use App\Modules\Balance\Wallet;
use App\Modules\Design\Credits;
use App\Modules\Design\DesignRefused;
use App\Modules\Design\Drafts;
use App\Modules\Design\Models\Add;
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
        [$old, $new] = [$this->shop($user), $this->shop($this->person('+8801712000002', 'Karim'), 'other')];
        $given = $this->waiting($old, 6);
        $kept = $this->waiting($new, 4);

        app(Tenant::class)->forget();
        DB::select('select wake_designs()');
        DB::select('select wake_designs()');

        app(Tenant::class)->enter($old);
        $this->assertSame(['failed', [['say' => 'failed.away']], 310], [$given->refresh()->state, $given->answer, app(Credits::class)->balance()]);
        app(Tenant::class)->enter($new);
        // 294 free ones, and ten taka for as many more.
        $this->assertSame(['waiting', 304], [$kept->refresh()->state, app(Credits::class)->balance()]);
    }

    public function test_a_card_that_nobody_answered_is_closed_and_gives_its_photo_back(): void
    {
        $user = $this->person();
        app(Tenant::class)->actAs($user->id);
        $shop = $this->shop($user);
        app(Tenant::class)->enter($shop);
        $card = function (string $photo, int $hours, bool $shown = false): Add {
            $turn = Turn::query()->create(['user_id' => Member::query()->value('user_id'), 'by_name' => 'Sabrina', 'way' => 'chat', 'said' => 'x', 'base' => 'x', 'state' => 'done', 'ended_at' => now(),
                'photo' => ['path' => $photo, 'width' => 9, 'height' => 9], 'draft' => $shown ? ['photo' => ['path' => $photo]] : null]);
            $add = Add::query()->create(['turn_id' => $turn->id, 'kind' => 'product', 'name' => 'Saree', 'price' => 100, 'with_photo' => true]);
            DB::table('design_adds')->where('id', $add->id)->update(['created_at' => now()->subHours($hours)]);

            return $add;
        };
        [$old, $new, $shown] = [$card('old', 25), $card('new', 23), $card('shown', 25, true)];

        app(Tenant::class)->forget();
        $this->assertSame(['old'], array_column(DB::select('select forget_adds(500) as path'), 'path'));
        $this->assertSame([], DB::select('select forget_adds(500) as path'));
        app(Tenant::class)->enter($shop);
        $this->assertSame(['left', 'open', 'left'], [$old->refresh()->state, $new->refresh()->state, $shown->refresh()->state]);
    }

    public function test_free_credits_end_and_the_money_does_not(): void
    {
        $user = $this->person();
        app(Tenant::class)->actAs($user->id);
        $shop = $this->shop($user);
        $turn = $this->waiting($shop, 1);
        $credits = app(Credits::class);
        $end = function () use ($shop): void {
            app(Tenant::class)->forget();
            DB::select('select end_free_credits()');
            DB::select('select end_free_credits()');
            app(Tenant::class)->enter($shop);
        };
        $end();
        $this->assertSame(294, $credits->free());

        // The day comes while a wish is being worked on. What comes back from it ends too.
        DB::table('credit_moves')->where('kind', 'start')->update(['created_at' => now()->subDays(91)]);
        $end();
        $this->assertSame([0, 10], [$credits->free(), $credits->balance()]);
        $this->assertSame(2, $credits->settle($turn->id, 2));
        $this->assertSame(4, $credits->free());
        $end();
        $this->assertSame([0, 10], [$credits->free(), $credits->balance()]);
        $this->assertSame([300, -6, -294, 4, -4], DB::table('credit_moves')->orderBy('id')->pluck('amount')->all());

        // Another shop of the same person begins without.
        app(Tenant::class)->actAs($user->id);
        $second = $this->shop($user, 'second');
        app(Tenant::class)->enter($second);
        $this->assertSame(0, $credits->free());
    }

    public function test_a_wish_is_paid_back_at_the_price_it_was_taken_for(): void
    {
        config(['poshora.design.start' => 2]);
        $user = $this->person();
        app(Tenant::class)->actAs($user->id);
        $shop = $this->shop($user);
        // Two free ones and four of the shop's own.
        $turn = $this->waiting($shop, 1);
        $credits = app(Credits::class);
        $this->assertSame([0, 600], [$credits->free(), Wallet::left()]);
        DB::table('use_prices')->insert(['what' => 'wish', 'from_day' => now()->toDateString(), 'price' => 300]);
        $this->assertSame(300, Wallet::price('wish'));
        $this->assertSame(3, $credits->settle($turn->id, 3));
        $this->assertSame([0, 900], [$credits->free(), Wallet::left()]);
        // It is over, so nothing comes back a second time.
        $turn->update(['state' => 'working']);
        $turn->update(['state' => 'done', 'ended_at' => now()]);
        $this->expectExceptionCode('PS404');
        DB::select('select settle_wish(?, 0)', [$turn->id]);
    }

    public function test_a_wish_that_costs_more_than_there_is_takes_nothing(): void
    {
        config(['poshora.design.start' => 2]);
        $user = $this->person();
        app(Tenant::class)->actAs($user->id);
        $shop = $this->shop($user);
        app(Tenant::class)->enter($shop);
        $turn = Turn::query()->create(['user_id' => $user->id, 'by_name' => 'Sabrina', 'way' => 'chat', 'said' => 'green', 'state' => 'waiting', 'base' => app(Drafts::class)->base()]);
        try {
            app(Credits::class)->hold($turn->id, 13);
            $this->fail('It was taken.');
        } catch (DesignRefused $e) {
            $this->assertSame('no_credits', $e->reason);
        }
        $this->assertSame([2, 1000], [app(Credits::class)->free(), Wallet::left()]);
    }
}
