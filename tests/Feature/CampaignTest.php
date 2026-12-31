<?php

namespace Tests\Feature;

use App\Modules\Accounts\Models\User;
use App\Modules\Ads\Actions\KeepSpend;
use App\Modules\Ads\AdFailed;
use App\Modules\Ads\Contracts\SpendReader;
use App\Modules\Ads\FromAd;
use App\Modules\Ads\Jobs\ReadSpend;
use App\Modules\Ads\Models\AdDay;
use App\Modules\Ads\Models\Campaign;
use App\Modules\Ads\Models\SpendAccount;
use App\Modules\Ads\Outside\MetaSpend;
use App\Modules\Buying\Actions\Buy;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\Variant;
use App\Modules\Orders\Actions\MoveOrder;
use App\Modules\Orders\Actions\WriteOrder;
use App\Modules\Orders\Basket;
use App\Modules\Orders\Buyer;
use App\Modules\Orders\Enums\OrderState;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\StaffOrder;
use App\Modules\Profit\ByCampaign;
use App\Modules\Profit\ByProduct;
use App\Modules\Profit\Khata;
use App\Modules\Profit\Models\CostEntry;
use App\Modules\Profit\Models\OrderCost;
use App\Modules\Profit\Period;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Shop;
use App\Support\Tenancy\Tenant;
use Illuminate\Http\Client\Request as Sent;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Which ad brought an order, what ads cost, and what is left of both. */
final class CampaignTest extends TestCase
{
    private const AT = '/s/rongdhonu/accounts/ads';

    private User $owner;

    private Shop $shop;

    private Variant $saree;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->person();
        $this->shop = $this->shop($this->owner);
        $this->enter();
        $this->saree = Variant::query()->create(['product_id' => Product::query()->create(['name' => 'Saree', 'status' => 'live'])->id, 'price' => 185000]);
        app(Buy::class)(['day' => $this->today(), 'supplier_id' => null, 'transport' => 0, 'paid' => 6000000, 'how' => 'cash', 'bill' => null, 'note' => null], [$this->saree->id => ['quantity' => 50, 'amount' => 6000000]], (string) Str::uuid());
    }

    private function enter(): void
    {
        app(Tenant::class)->actAs($this->owner->id);
        app(Tenant::class)->enter($this->shop);
    }

    private function today(int $before = 0): string
    {
        return now('Asia/Dhaka')->subDays($before)->format('Y-m-d');
    }

    private function month(): Period
    {
        return Period::month(now('Asia/Dhaka')->format('Y-m')) ?? $this->fail('No such month.');
    }

    private function order(?Campaign $from, OrderState $to, int $charge = 13000): Order
    {
        $order = app(WriteOrder::class)->take(new StaffOrder(new Buyer('Labonee', '+8801819336200', 'House 14', 'dhaka'), Basket::of([$this->saree->id => 1]), 7000, 0, 192000), 'hand', (string) Str::uuid());
        $order->update(['campaign_id' => $from?->id]);
        foreach (['confirmed', 'packed', 'sent', ...($to === OrderState::Sent ? [] : [$to->value])] as $step) {
            $order = app(MoveOrder::class)($order->id, OrderState::from($step), $order->refresh()->version, true);
        }
        OrderCost::query()->create(['order_id' => $order->id, 'source' => 'person', 'amount' => $charge]);

        return $order;
    }

    public function test_all_campaigns_together_are_the_month(): void
    {
        $eid = Campaign::query()->create(['place' => 'meta', 'outside_id' => '12021', 'name' => 'Eid']);
        $shawl = Campaign::query()->create(['place' => 'other', 'name' => 'Shawl']);
        // A sale leaves 1,920 - 1,200 - 130 = 590.
        foreach ([[$eid, OrderState::Delivered], [$eid, OrderState::Delivered], [$eid, OrderState::Returned], [$shawl, OrderState::Sent], [$shawl, OrderState::Delivered], [null, OrderState::Delivered]] as [$from, $to]) {
            $this->order($from, $to);
        }
        app(KeepSpend::class)->type($eid, $this->today(), $this->today(), 50000);
        app(KeepSpend::class)->type($shawl, $this->today(), $this->today(), 80000);
        CostEntry::query()->create(['once_key' => (string) Str::uuid(), 'day' => $this->today(), 'kind' => 'ads', 'amount' => 10000]);
        CostEntry::query()->create(['once_key' => (string) Str::uuid(), 'day' => $this->today(), 'kind' => 'rent', 'amount' => 7777]);

        $found = app(ByCampaign::class)->of($this->month());
        $this->assertSame([
            ['Eid', 3, 0, 2, 1, 50000, 2 * 59000 - 13000 - 50000, 25000],
            ['Shawl', 2, 1, 1, 0, 80000, 59000 - 80000, 80000],
            [null, 1, 0, 1, 0, 0, 59000, null],
        ], array_map(fn (array $row) => [$row['name'], $row['placed'], $row['way'], $row['delivered'], $row['back'], $row['ads'], $row['left'], $row['each']], $found['rows']));

        $khata = app(Khata::class)->of($this->month());
        $this->assertSame(140000, $khata['costs']['ads']);
        $this->assertSame($khata['left'] + 7777, array_sum(array_column($found['rows'], 'left')) - $found['other_ads']);
        $products = app(ByProduct::class)->of($this->month());
        $this->assertSame($khata['left'] + 7777, array_sum(array_column($products['products'], 'left')) - $products['ads_left']);
    }

    public function test_a_day_that_is_read_twice_or_typed_before_counts_once_and_keeps_its_rate(): void
    {
        $account = SpendAccount::query()->create(['place' => 'meta', 'code' => '1234567', 'secret' => 'key', 'key_end' => 'x', 'rate' => '125.50'])->refresh();
        $rows = fn (string $spend) => [['id' => '120210000000001', 'name' => 'Eid', 'day' => $this->today(1), 'spend' => $spend, 'currency' => 'USD']];
        $reader = new class implements SpendReader
        {
            /** @var list<array{id: string, name: string, day: string, spend: string, currency: string}> */
            public array $rows = [];

            /** @var list<string> */
            public array $asked = [];

            public function campaignOf(SpendAccount $account, string $ad): ?array
            {
                return null;
            }

            public function read(SpendAccount $account, string $from, string $to): array
            {
                $this->asked[] = "$from $to";

                return $this->rows;
            }
        };
        $this->app->instance(SpendReader::class, $reader);
        $typed = Campaign::known('meta', '120210000000001', null);
        $this->assertNotNull($typed);
        $this->assertSame(0, app(KeepSpend::class)->type($typed, $this->today(2), $this->today(1), 100001));
        $this->assertSame([50000, 50001], AdDay::query()->orderBy('amount')->pluck('amount')->all());

        $reader->rows = $rows('4.00');
        (new ReadSpend($this->shop->id, $account->id))->handle(app(Tenant::class), app(KeepSpend::class));
        $this->enter();
        $this->assertSame([50200, 'read', 'ok'], [AdDay::query()->where('day', $this->today(1))->sole()->amount, AdDay::query()->where('day', $this->today(1))->sole()->how, $account->refresh()->state]);
        $this->assertSame('Eid', $typed->refresh()->name);

        // Meta corrects the day; the dollar has become dearer since. The day keeps its own rate.
        $account->update(['rate' => '200']);
        $reader->rows = $rows('4.10');
        app(KeepSpend::class)->read($account->refresh());
        $this->assertSame((int) round(4.10 * 125.5 * 100), AdDay::query()->where('day', $this->today(1))->sole()->amount);
        $this->assertSame([$this->today(31).' '.$this->today(), $this->today(3).' '.$this->today()], $reader->asked);
        // What the account tells is not typed over.
        $this->assertNull(app(KeepSpend::class)->type($typed, $this->today(3), $this->today(), 5));
        // The day before cost nothing, says the account: it leaves such days out.
        $this->assertSame(1, AdDay::query()->count());
        // The amount is worked out by the database, whatever is sent.
        DB::table('ad_days')->update(['amount' => 1]);
        $this->assertSame(0, AdDay::query()->where('amount', 1)->count());
    }

    /** @param list<array{id: string, name: string, day: string, spend: string, currency: string}> $rows */
    private function told(array $rows): string
    {
        $this->app->instance(SpendReader::class, new class($rows) implements SpendReader
        {
            /** @param list<array{id: string, name: string, day: string, spend: string, currency: string}> $rows */
            public function __construct(private readonly array $rows) {}

            public function campaignOf(SpendAccount $account, string $ad): ?array
            {
                return null;
            }

            public function read(SpendAccount $account, string $from, string $to): array
            {
                return $this->rows;
            }
        });
        $account = SpendAccount::query()->first() ?? SpendAccount::query()->create(['place' => 'meta', 'code' => '1234567', 'secret' => 'key', 'key_end' => 'x', 'rate' => '125'])->refresh();
        (new ReadSpend($this->shop->id, $account->id))->handle(app(Tenant::class), app(KeepSpend::class));
        $this->enter();

        return $account->refresh()->state;
    }

    /** @return array{id: string, name: string, day: string, spend: string, currency: string} */
    private function row(string $spend, int $before = 0, string $currency = 'USD'): array
    {
        return ['id' => '120210000000001', 'name' => 'Eid sarees', 'day' => $this->today($before), 'spend' => $spend, 'currency' => $currency];
    }

    /** @param array<string, mixed> $data */
    private function type(array $data): void
    {
        $this->actingAs($this->owner)->post(self::AT, $data + ['place' => 'meta', 'from' => $this->today(), 'to' => $this->today()])->assertRedirect()->assertSessionHasNoErrors();
        $this->enter();
    }

    public function test_a_campaign_typed_by_name_and_told_by_the_account_costs_once(): void
    {
        $this->type(['name' => 'eid Sarees', 'amount' => '1250']);
        $this->assertSame('ok', $this->told([$this->row('10.00')]));
        $this->assertSame([1, 125000, '120210000000001'], [Campaign::query()->count(), (int) AdDay::query()->sum('amount'), Campaign::query()->sole()->outside_id]);
        // The other way round the page refuses it.
        $this->post(self::AT, ['name' => 'EID sarees', 'place' => 'meta', 'from' => $this->today(), 'to' => $this->today(), 'amount' => '1250'])->assertSessionHasErrors('amount');
        $this->enter();
        $this->assertSame(1, Campaign::query()->count());
        // A stranger can put any name into a link. That one is not taken by its name.
        Campaign::known('google', '20987654321', 'Eid sarees');
        $this->post(self::AT, ['name' => 'Eid sarees', 'place' => 'google', 'from' => $this->today(), 'to' => $this->today(), 'amount' => '5'])->assertSessionHasErrors('name');
        $this->enter();
        // The same name on TikTok is another campaign.
        $this->type(['name' => 'Eid sarees', 'place' => 'tiktok', 'amount' => '300']);
        $this->assertSame([2, 155000], [Campaign::query()->where('place', '<>', 'google')->count(), (int) AdDay::query()->sum('amount')]);
    }

    public function test_typed_under_another_name_is_shown_and_can_be_taken_away(): void
    {
        $this->type(['name' => 'Boost of Friday', 'amount' => '1250']);
        $this->told([$this->row('10.00')]);
        $mine = Campaign::query()->whereNull('outside_id')->sole();
        $this->get(self::AT)->assertOk()->assertInertia(fn ($page) => $page->where('twice', [['id' => $mine->id, 'name' => 'Boost of Friday', 'amount' => 125000]]));
        $seen = ['month' => substr($this->today(), 0, 7), 'amount' => 125000];
        $this->delete(self::AT."/$mine->id/typed", ['amount' => 100000] + $seen)->assertSessionHasErrors('twice');
        $this->delete(self::AT."/$mine->id/typed", $seen)->assertRedirect()->assertSessionHasNoErrors();
        $this->delete(self::AT.'/'.Campaign::query()->whereNotNull('outside_id')->sole()->id.'/typed', $seen)->assertNotFound();
        $this->enter();
        $this->assertSame(125000, (int) AdDay::query()->sum('amount'));
        $this->assertSame(1, DB::table('audit_entries')->where('action', 'ads.typed_gone')->count());
    }

    public function test_only_the_month_on_the_page_is_taken_away(): void
    {
        foreach (['2026-10-20' => '9000', '2026-11-20' => '8000', '2026-12-20' => '1250'] as $day => $amount) {
            $this->travelTo(Carbon::parse("$day 12:00", 'Asia/Dhaka'));
            $this->told([$this->row('10.00', 5)]);
            $this->type(['name' => 'Boosts', 'amount' => $amount]);
        }
        $id = Campaign::query()->whereNull('outside_id')->sole()->id;
        $typed = fn () => (int) AdDay::query()->where('how', 'typed')->sum('amount');
        $this->assertSame(1825000, $typed());
        $this->delete(self::AT."/$id/typed", ['month' => '2026-12', 'amount' => 125000])->assertRedirect()->assertSessionHasNoErrors();
        $this->enter();
        $this->assertSame(1700000, $typed());
    }

    public function test_days_that_no_connection_read_can_be_typed(): void
    {
        $this->travelTo(Carbon::parse('2026-10-20 12:00', 'Asia/Dhaka'));
        $this->told([$this->row('10.00', 5)]);
        $this->actingAs($this->owner)->delete(self::AT.'/account')->assertRedirect()->assertSessionHasNoErrors();
        $this->enter();
        $this->travelTo(Carbon::parse('2026-12-20 12:00', 'Asia/Dhaka'));
        $this->told([$this->row('10.00', 5)]);
        $id = Campaign::query()->sole()->id;
        $this->type(['campaign' => $id, 'from' => '2026-11-01', 'to' => '2026-11-01', 'amount' => '5000']);
        $this->assertSame(500000, (int) AdDay::query()->where('day', '2026-11-01')->sum('amount'));
        // What the first connection read stays as it is.
        $this->post(self::AT, ['campaign' => $id, 'from' => '2026-10-14', 'to' => '2026-10-16', 'amount' => '1'])->assertSessionHasErrors('amount');
        $this->enter();
        $this->assertSame(125000, (int) AdDay::query()->where('day', '2026-10-15')->sum('amount'));
    }

    public function test_a_name_from_a_link_can_be_chosen_also_when_many_are_newer(): void
    {
        Campaign::known('other', 'fb/eid', 'Eid');
        DB::statement("insert into campaigns (shop_id, place, outside_id, name) select {$this->shop->id}, 'other', '/x'||g, 'x'||g from generate_series(1, 250) g");
        $this->actingAs($this->owner)->post(self::AT, ['name' => 'Eid', 'place' => 'other', 'from' => $this->today(), 'to' => $this->today(), 'amount' => '5'])->assertSessionHasErrors('name');
        $this->get(self::AT)->assertInertia(fn ($page) => $page->has('campaigns', 201)->where('campaigns.200.name', 'Eid'));
    }

    public function test_an_account_in_other_money_is_not_read_as_dollars(): void
    {
        $this->assertSame('money', $this->told([$this->row('1000.00', currency: 'INR')]));
        $this->assertSame(0, AdDay::query()->count());
        SpendAccount::query()->update(['next_at' => now()->subMinute()]);
        $this->assertCount(0, DB::select('select * from spend_due(10)'));
    }

    public function test_the_rate_of_read_days_changes_only_when_the_owner_says_so(): void
    {
        $this->told([$this->row('10.00', 1)]);
        $account = ['code' => '1234567', 'rate' => '215'];
        $this->actingAs($this->owner)->post(self::AT.'/account', $account)->assertRedirect()->assertSessionHasNoErrors();
        $this->enter();
        $this->told([$this->row('10.00', 1)]);
        $this->assertSame(125000, (int) AdDay::query()->sum('amount'));
        $this->post(self::AT.'/account', ['again' => true] + $account)->assertRedirect()->assertSessionHasNoErrors();
        $this->enter();
        $this->assertSame(215000, (int) AdDay::query()->sum('amount'));
    }

    public function test_a_rate_put_right_in_the_first_month_leaves_no_old_day_behind(): void
    {
        $this->told(array_map(fn (int $before) => $this->row('10.00', $before), range(0, 31)));
        $this->travel(5)->days();
        $this->actingAs($this->owner)->post(self::AT.'/account', ['code' => '1234567', 'rate' => '130', 'again' => true])->assertRedirect()->assertSessionHasNoErrors();
        $this->enter();
        $this->assertSame([32, 0], [AdDay::query()->count(), AdDay::query()->where('rate', '<>', '130')->count()]);
    }

    public function test_without_an_account_every_day_can_be_typed(): void
    {
        $this->told([$this->row('2.00')]);
        $this->actingAs($this->owner)->delete(self::AT.'/account')->assertRedirect()->assertSessionHasNoErrors();
        $this->enter();
        $this->type(['campaign' => Campaign::query()->sole()->id, 'amount' => '1250']);
        $this->assertSame([125000, 'typed'], [AdDay::query()->sole()->amount, AdDay::query()->sole()->how]);
        // A second number takes the place of the first, and the page says so.
        $this->type(['campaign' => Campaign::query()->sole()->id, 'amount' => '300']);
        $this->assertStringContainsString('1,250', (string) session('note'));
    }

    public function test_names_from_links_do_not_crowd_out_the_account_and_can_be_changed(): void
    {
        $this->assertSame('/seen', Campaign::known('other', '/seen', "\u{200B}")?->name);
        DB::insert("insert into campaigns (shop_id, place, outside_id, name) select ?, 'other', '/x'||g, 'x'||g from generate_series(1, ?) g", [$this->shop->id, Campaign::MOST]);
        $this->assertNull(Campaign::known('other', '/one-more', 'one more'));
        $this->told([$this->row('10.00')]);
        $this->assertSame(125000, (int) AdDay::query()->sum('amount'));

        $from_link = Campaign::query()->where('outside_id', '/x1')->sole();
        $this->actingAs($this->owner)->post(self::AT."/$from_link->id/name", ['name' => "Page\u{202E} post"])->assertRedirect()->assertSessionHasNoErrors();
        $this->post(self::AT."/$from_link->id/name", ['name' => "\u{200B}"])->assertSessionHasErrors('name');
        $this->enter();
        $this->assertSame('Page post', $from_link->refresh()->name);
        $this->post(self::AT.'/'.Campaign::query()->where('place', 'meta')->sole()->id.'/name', ['name' => 'Mine'])->assertConflict();
        $this->enter();
    }

    public function test_the_words_behind_a_link_are_read_and_nothing_else(): void
    {
        $read = fn (string $query, array $more = []) => FromAd::inAddress(Request::create("/?$query", server: $more));
        $again = fn (?FromAd $sign) => $sign === null ? null : FromAd::inCookie(Request::create('/', cookies: [FromAd::COOKIE => $sign->write()]));
        foreach (['ps=meta&pc={{campaign.id}}&pn={{campaign.name}}', 'ps=x&pc=12021', 'ps=meta&pc=12a21', 'ps[]=meta&pc=12021', 'pc=12021', 'utm_campaign=', 'utm_campaign=__CAMPAIGN_NAME__', ''] as $odd) {
            $this->assertNull($read($odd), $odd);
        }
        $this->assertNull($read('ps=meta&pc=12021', ['HTTP_SEC_GPC' => '1']));
        foreach (['x', base64_encode('["meta","12021"]'), base64_encode('{"a":"meta","b":"12021","c":""}'), base64_encode('["meta","DROP",""]'), base64_encode('["meta",12021,""]'), str_repeat('a', 3000)] as $odd) {
            $this->assertNull(FromAd::inCookie(Request::create('/', cookies: [FromAd::COOKIE => $odd])), $odd);
        }
        $order = $this->order(null, OrderState::Sent);
        foreach (['ps=meta&pc=120210000000009&pn='.rawurlencode('ঈদ <b>সেল</b>') => ['meta', '120210000000009', 'ঈদ <b>সেল</b>'], 'utm_source=News&utm_campaign=Winter' => ['other', 'news/winter', 'Winter']] as $query => $wanted) {
            $sign = $again($read($query));
            $this->assertNotNull($sign);
            $sign->keep($order->refresh());
            $campaign = Campaign::query()->findOrFail($order->refresh()->campaign_id);
            $this->assertSame($wanted, [$campaign->place, $campaign->outside_id, $campaign->name]);
        }
        // The same ad again is the same campaign.
        $again($read('ps=meta&pc=120210000000009'))?->keep($order);
        $this->assertSame(2, Campaign::query()->count());
    }

    public function test_the_shop_remembers_the_ad_until_the_order(): void
    {
        $this->shop->update(['status' => 'live']);
        $page = $this->get('http://rongdhonu.poshora.test/product/'.$this->saree->product_id.'?ps=meta&pc=120210000000009&pn=Eid')->assertOk();
        $page->assertCookie(FromAd::COOKIE, encrypted: false);
        $this->get('http://rongdhonu.poshora.test/product/'.$this->saree->product_id)->assertOk()->assertCookieMissing(FromAd::COOKIE);
    }

    public function test_meta_is_asked_with_the_key_in_the_head_and_page_by_page(): void
    {
        $row = fn (string $id, string $spend) => ['campaign_id' => $id, 'campaign_name' => 'Eid', 'date_start' => $this->today(), 'date_stop' => $this->today(), 'spend' => $spend, 'account_currency' => 'USD'];
        Http::preventStrayRequests();
        Http::fakeSequence()->push(['data' => [$row('120210', '4.5')], 'paging' => ['cursors' => ['after' => 'NEXT'], 'next' => 'https://evil.example/steal']])
            ->push(['data' => [$row('120211', '7')], 'paging' => ['cursors' => ['after' => 'END']]])
            ->push(['data' => [$row('120211', '-7')]])->push(['error' => ['code' => 190, 'message' => 'secret-token ended']], 400);
        $account = SpendAccount::query()->create(['place' => 'meta', 'code' => '1234567', 'secret' => 'secret-token', 'key_end' => 'x', 'rate' => '125'])->refresh();

        $rows = (new MetaSpend)->read($account, $this->today(3), $this->today());
        $this->assertSame(['4.50', '7.00'], array_column($rows, 'spend'));
        Http::assertSent(fn (Sent $sent) => str_starts_with($sent->url(), 'https://graph.facebook.com/v27.0/act_1234567/insights?') && ! str_contains($sent->url(), 'secret') && $sent->hasHeader('Authorization', 'Bearer secret-token'));
        Http::assertSentCount(2);
        foreach (['refused', 'keys'] as $why) {
            try {
                (new MetaSpend)->read($account, $this->today(3), $this->today());
                $this->fail('That is no answer.');
            } catch (AdFailed $e) {
                $this->assertSame($why, $e->why);
                $this->assertStringNotContainsString('secret', $e->getMessage());
            }
        }
    }

    public function test_the_page_types_connects_and_hides_the_key(): void
    {
        $this->actingAs($this->owner);
        $this->get(self::AT)->assertOk();
        $this->post(self::AT, ['from' => $this->today(1), 'to' => $this->today(), 'amount' => '500'])->assertSessionHasErrors('name');
        $this->post(self::AT, ['name' => 'Boost', 'place' => 'meta', 'from' => $this->today(), 'to' => $this->today(1), 'amount' => '500'])->assertSessionHasErrors('to');
        $this->post(self::AT, ['name' => 'Boost', 'place' => 'meta', 'from' => $this->today(100), 'to' => $this->today(), 'amount' => '500'])->assertSessionHasErrors('to');
        foreach (['500', '700.50'] as $amount) {
            $this->post(self::AT, ['name' => 'boost', 'place' => 'meta', 'from' => $this->today(1), 'to' => $this->today(), 'amount' => $amount])->assertSessionHasNoErrors();
        }
        $this->enter();
        $this->assertSame([1, 70050], [Campaign::query()->count(), (int) AdDay::query()->sum('amount')]);
        $this->post(self::AT, ['campaign' => Campaign::query()->sole()->id, 'from' => $this->today(1), 'to' => $this->today(), 'amount' => '0'])->assertSessionHasNoErrors();
        $this->enter();
        $this->assertSame(0, AdDay::query()->count());

        $key = 'EAAB'.str_repeat('x', 60).'9876';
        $this->post(self::AT.'/account', ['code' => 'act_1234567', 'rate' => '125'])->assertSessionHasErrors('keys.token');
        $this->post(self::AT.'/account', ['code' => 'my account', 'rate' => '1', 'keys' => ['token' => 'short']])->assertSessionHasErrors(['code', 'rate', 'keys.token']);
        $this->post(self::AT.'/account', ['code' => 'act_1234567', 'rate' => '125.5', 'keys' => ['token' => $key]])->assertSessionHasNoErrors();
        $page = $this->get(self::AT)->assertOk();
        $this->assertSame(['1234567', '9876', '125.5', 'new'], [$page->inertiaProps('account.code'), $page->inertiaProps('account.key_end'), $page->inertiaProps('account.rate'), $page->inertiaProps('account.state')]);
        $page->assertDontSee($key);
        $this->enter();
        $this->assertStringNotContainsString($key, (string) DB::table('spend_accounts')->value('secret'));
        $this->assertStringNotContainsString($key, (string) json_encode(DB::table('audit_entries')->get()));
        // The whole test is one transaction, so the clock of the database stands still while ours goes on.
        SpendAccount::query()->update(['next_at' => now()->subMinute()]);
        $this->assertCount(1, DB::select('select * from spend_due(10)'));
        $this->assertCount(0, DB::select('select * from spend_due(10)'));
        $this->delete(self::AT.'/account')->assertSessionHasNoErrors();
        $this->enter();
        $this->assertSame(0, SpendAccount::query()->count());
    }

    public function test_a_person_says_where_an_order_came_from(): void
    {
        $order = $this->order(null, OrderState::Sent);
        $campaign = Campaign::query()->create(['place' => 'other', 'name' => 'Page post']);
        $this->actingAs($this->owner)->post("/s/rongdhonu/orders/$order->id/campaign", ['campaign' => $campaign->id])->assertSessionHasNoErrors();
        $this->enter();
        $this->assertSame($campaign->id, $order->refresh()->campaign_id);
        $this->post("/s/rongdhonu/orders/$order->id/campaign", ['campaign' => 999999])->assertNotFound();
        $this->post("/s/rongdhonu/orders/$order->id/campaign", ['campaign' => null])->assertSessionHasNoErrors();
        $this->enter();
        $this->assertNull($order->refresh()->campaign_id);

        $staff = $this->person('+8801712000002', 'Rafi');
        $this->seat($this->shop, $staff, Role::OrderStaff);
        $this->actingAs($staff)->get(self::AT)->assertForbidden();
        $this->actingAs($staff)->post(self::AT.'/account', [])->assertForbidden();
        $stranger = $this->person('+8801712000003', 'Other');
        $this->shop($stranger, 'onno');
        $this->actingAs($stranger)->post('/s/onno/accounts/ads', ['campaign' => $campaign->id, 'from' => $this->today(), 'to' => $this->today(), 'amount' => '5'])->assertNotFound();
        $this->actingAs($stranger)->get(self::AT)->assertNotFound();
    }

    public function test_a_link_cannot_rename_a_campaign_and_only_settings_people_touch_the_account(): void
    {
        $this->enter();
        $this->assertSame('120210000000007', Campaign::known('meta', '120210000000007', null)?->name);
        $this->assertSame('Eid', Campaign::known('meta', '120210000000007', 'Eid')?->name);
        $this->assertSame('Eid', Campaign::known('meta', '120210000000007', 'Written by a stranger')?->name);
        $this->assertSame('Eid sarees', Campaign::known('meta', '120210000000007', 'Eid sarees', true)?->name);

        $account = ['code' => '1234567', 'keys' => ['token' => str_repeat('k', 40)], 'rate' => '125'];
        $this->actingAs($this->owner)->post(self::AT.'/account', $account)->assertSessionHasNoErrors();
        // The kept key is not carried over to another account.
        $this->post(self::AT.'/account', ['code' => '7654321', 'rate' => '125'])->assertSessionHasErrors('keys.token');
        $this->post(self::AT.'/account', ['code' => '1234567', 'rate' => '126'])->assertSessionHasNoErrors();

        $this->enter();
        $person = $this->person('+8801712000088', 'Counts');
        $this->seat($this->shop, $person, Role::Accounts);
        $this->actingAs($person);
        $this->get(self::AT)->assertOk()->assertInertia(fn ($page) => $page->where('mayConnect', false));
        $this->post(self::AT.'/account', $account)->assertForbidden();
        $this->delete(self::AT.'/account')->assertForbidden();
    }
}
