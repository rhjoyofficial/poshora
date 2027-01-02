<?php

namespace Tests\Feature;

use App\Modules\Accounts\Models\User;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\Variant;
use App\Modules\Couriers\Actions\KeepAnswer;
use App\Modules\Couriers\CourierDesk;
use App\Modules\Couriers\CourierFailed;
use App\Modules\Couriers\Enums\CourierName;
use App\Modules\Couriers\Enums\Phase;
use App\Modules\Couriers\Jobs\TellOfAccount;
use App\Modules\Couriers\Models\CourierAccount;
use App\Modules\Couriers\Models\Parcel;
use App\Modules\Couriers\Said;
use App\Modules\Orders\Actions\MoveOrder;
use App\Modules\Orders\Actions\WriteOrder;
use App\Modules\Orders\Basket;
use App\Modules\Orders\Buyer;
use App\Modules\Orders\Enums\OrderState;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\StaffOrder;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Shops\Enums\Permission;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Shop;
use App\Modules\Stock\Enums\Kind;
use App\Modules\Stock\StockBook;
use App\Support\Tenancy\Tenant;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Page;
use Tests\TestCase;

/** The courier screens, and what strangers and colleagues get to see of them. */
final class CourierPagesTest extends TestCase
{
    private const AT = '/s/rongdhonu';

    private User $owner;

    private Shop $mine;

    private Variant $sari;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        // Nobody is called: these tests are about the pages.
        $this->app->instance(CourierDesk::class, new CourierDesk(practice: true));
        $this->owner = $this->person();
        $this->mine = $this->shop($this->owner);
        $this->inShop(function (): void {
            $this->mine->update(['status' => 'live']);
            ShopFront::mine()->update(['delivery_dhaka' => 7000, 'delivery_outside' => 13000, 'show_phone' => false]);
            $product = Product::query()->create(['name' => 'Sari', 'status' => 'live']);
            $this->sari = Variant::query()->create(['product_id' => $product->id, 'price' => 100000]);
            app(StockBook::class)->move($this->sari->id, Kind::Opening, 50);
        });
        $this->actingAs($this->owner);
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $work
     * @return T
     */
    private function inShop(\Closure $work): mixed
    {
        return app(Tenant::class)->run($this->mine, $work);
    }

    private function account(CourierName $courier = CourierName::Steadfast, ?string $place = null): CourierAccount
    {
        return $this->inShop(function () use ($courier, $place): CourierAccount {
            $door = bin2hex(random_bytes(20));

            return CourierAccount::query()->create([
                'courier' => $courier, 'keys' => array_fill_keys($courier->asksFor(), 'very-secret'), 'key_end' => 'cret', 'place' => $place, 'place_name' => $place,
                'door' => $door, 'door_hash' => hash('sha256', $door), 'door_secret' => 'knock-knock',
            ])->refresh();
        });
    }

    private function order(OrderState $state = OrderState::Packed, string $phone = '+8801819336200'): Order
    {
        return $this->inShop(function () use ($state, $phone): Order {
            $order = app(WriteOrder::class)->take(new StaffOrder(new Buyer('Labonee', $phone, 'House 14, Road 3', 'dhaka'), Basket::of([$this->sari->id => 1]), null, 0, 107000), 'hand', (string) Str::uuid());
            foreach ([OrderState::Confirmed, OrderState::Packed, OrderState::Sent, OrderState::Delivered] as $to) {
                if ($order->state === $state) {
                    break;
                }
                $order = app(MoveOrder::class)($order->id, $to, $order->version, true);
            }

            return $order;
        });
    }

    /** @return array<string, mixed> */
    private function row(Order $order, int $weight = 500): array
    {
        return ['order' => $order->id, 'seen' => $order->version, 'weight' => $weight];
    }

    private function parcel(Order $order): ?Parcel
    {
        return $this->inShop(fn () => Parcel::query()->where('order_id', $order->id)->orderByDesc('id')->first());
    }

    private function booked(Order $order, Phase $phase = Phase::Waiting): Parcel
    {
        $this->post(self::AT."/orders/$order->id/parcel", ['account' => $this->inShop(fn () => CourierAccount::query()->firstOrFail()->id), 'seen' => $order->version, 'weight' => 500])->assertSessionHasNoErrors();
        $parcel = $this->parcel($order);
        $this->assertNotNull($parcel);
        $this->inShop(fn () => app(KeepAnswer::class)->said($parcel->id, new Said('x', $phase, 'C'.$parcel->id, 'SFR-'.$parcel->id.'-AB', 6000), now()));

        return $parcel->refresh();
    }

    public function test_keys_are_checked_then_kept_and_never_shown_again(): void
    {
        $this->withSession(['proved_at' => now()->getTimestamp()]);
        $this->get(self::AT.'/couriers/accounts')->assertOk()->assertInertia(fn (Page $page) => $page->component('couriers/accounts')->has('couriers', 3)->where('couriers.0.account', null));

        $this->from(self::AT.'/couriers/accounts')->post(self::AT.'/couriers/accounts/steadfast', ['keys' => ['api_key' => 'wrong', 'secret_key' => 'typed-secret']])
            ->assertSessionHasErrors('keys.api_key');
        $this->assertStringNotContainsString('typed-secret', (string) json_encode(session()->all()));
        $this->assertSame(0, $this->inShop(fn () => CourierAccount::query()->count()));

        $this->post(self::AT.'/couriers/accounts/steadfast', ['keys' => ['api_key' => 'abcd-9876', 'secret_key' => 'typed-secret']])->assertSessionHasNoErrors();
        $page = $this->get(self::AT.'/couriers/accounts')->assertOk()->assertInertia(fn (Page $page) => $page->where('couriers.0.account.end', '9876')->where('couriers.0.account.usual', true)->where('couriers.0.account.ready', true));
        $page->assertDontSee('typed-secret')->assertDontSee('abcd-9876');

        // Anything that was not asked for is refused, and a courier that is not offered is not there.
        $this->post(self::AT.'/couriers/accounts/steadfast', ['keys' => ['api_key' => 'a', 'secret_key' => 'b', 'more' => 'c']])->assertSessionHasErrors('keys');
        $this->post(self::AT.'/couriers/accounts/paperfly', ['keys' => []])->assertNotFound();
        config(['poshora.couriers.on' => ['steadfast']]);
        $this->post(self::AT.'/couriers/accounts/pathao', ['keys' => []])->assertNotFound();
        $this->get(self::AT.'/staff')->assertInertia(fn (Page $page) => $page->where('history.0.action', 'courier.keys_saved'));
    }

    public function test_the_owner_hears_when_the_money_of_parcels_goes_elsewhere(): void
    {
        $keys = ['keys' => ['api_key' => 'abcd-9876', 'secret_key' => 'typed-secret']];
        // An open computer is not enough.
        $this->withSession(['proved_at' => now()->subMinutes(11)->getTimestamp()]);
        $this->post(self::AT.'/couriers/accounts/steadfast', $keys)->assertRedirect('/prove');
        $this->assertSame(0, $this->inShop(fn () => CourierAccount::query()->count()));
        $this->withSession(['proved_at' => now()->getTimestamp()]);
        $this->post(self::AT.'/couriers/accounts/steadfast', $keys)->assertSessionHasNoErrors();
        Queue::assertPushed(TellOfAccount::class, 1);

        $this->account(CourierName::Redx);
        foreach ([1, 2] as $ignored) {
            $this->post(self::AT.'/couriers/accounts/redx/usual')->assertSessionHasNoErrors();
        }
        // The second press changes nothing, so nobody hears of it.
        Queue::assertPushed(TellOfAccount::class, 2);
        $this->assertSame('redx', $this->inShop(fn () => CourierAccount::query()->where('usual', true)->sole()->courier->value));
        $this->get(self::AT.'/staff')->assertInertia(fn (Page $page) => $page->where('history.0.action', 'courier.usual'));

        $job = Queue::pushed(TellOfAccount::class)->last();
        $this->assertInstanceOf(TellOfAccount::class, $job);
        app()->call([$job, 'handle']);
        $sent = end($this->sms->sent) ?: ['phone' => '', 'text' => ''];
        $this->assertSame($this->owner->phone, $sent['phone']);
        $this->assertStringContainsString('cret', $sent['text']);

        $this->withSession(['proved_at' => now()->subMinutes(11)->getTimestamp()]);
        $this->post(self::AT.'/couriers/accounts/steadfast/usual')->assertRedirect('/prove');
    }

    public function test_a_pickup_place_comes_from_the_list_of_the_courier(): void
    {
        $this->withSession(['proved_at' => now()->getTimestamp()]);
        $this->post(self::AT.'/couriers/accounts/pathao', ['keys' => ['client_id' => 'id12', 'client_secret' => 's', 'username' => 'u', 'password' => 'p']])->assertSessionHas('places');
        $account = $this->inShop(fn () => CourierAccount::query()->firstOrFail());
        $order = $this->order();
        $this->post(self::AT."/orders/$order->id/parcel", ['account' => $account->id, 'seen' => $order->version, 'weight' => 500])->assertSessionHasErrors('parcel');

        $this->post(self::AT.'/couriers/accounts/pathao/place', ['place' => '999'])->assertSessionHasErrors('place');
        $this->post(self::AT.'/couriers/accounts/pathao/place', ['place' => '102'])->assertSessionHasNoErrors();
        $this->assertSame('Dhanmondi 27', $this->inShop(fn () => $account->refresh()->place_name));
        $this->post(self::AT."/orders/$order->id/parcel", ['account' => $account->id, 'seen' => $order->version, 'weight' => 500])->assertSessionHasNoErrors();
        $this->delete(self::AT.'/couriers/accounts/pathao')->assertSessionHasErrors('forget');
    }

    public function test_many_go_at_once_and_one_that_cannot_stops_nobody(): void
    {
        $account = $this->account();
        [$one, $two, $old] = [$this->order(), $this->order(OrderState::Confirmed), $this->order()];
        $this->get(self::AT.'/couriers')->assertInertia(fn (Page $page) => $page->component('couriers/index')->where('counts.book', 3)->has('orders', 3)->where('orders.0.packed', true)->where('orders.2.packed', false)->where('batch', null));

        $answer = $this->post(self::AT.'/couriers/book', ['account' => $account->id, 'rows' => [$this->row($one), $this->row($two, 1200), ['seen' => 0] + $this->row($old)]]);
        $started = [$this->parcel($one)?->id, $this->parcel($two)?->id];
        $answer->assertRedirect(self::AT.'/couriers?sent='.urlencode(implode(',', $started)));
        $this->assertSame([1200, null], [$this->parcel($two)?->weight, $this->parcel($old)]);
        $this->get((string) $answer->headers->get('Location'))->assertInertia(fn (Page $page) => $page
            ->where('batch.open', 2)->where('batch.booked', 0)->has('not_started', 1)->where('not_started.0.number', $old->number)->where('counts.book', 1));

        $this->inShop(function () use ($started): void {
            app(KeepAnswer::class)->said((int) $started[0], new Said('in_review', Phase::Waiting, '77', 'SFR77', 6000), now());
            app(KeepAnswer::class)->failed((int) $started[1], new CourierFailed('refused', ['phone']));
        });
        $this->get(self::AT.'/couriers?sent='.implode(',', $started))->assertInertia(fn (Page $page) => $page
            ->where('batch.open', 0)->where('batch.orders', [$one->id])->where('batch.stopped.0.order.number', $two->number)
            // It waits for a new try, with its reason.
            ->where('counts.book', 2)->where('orders.1.why', fn (string $why) => str_contains($why, 'ফোন নম্বর'))->where('orders.1.weight', 1200));

        // A second press of the same button books nothing twice.
        $this->post(self::AT.'/couriers/book', ['account' => $account->id, 'rows' => [$this->row($one)]])->assertSessionHas('not_started');
        $this->assertSame(1, $this->inShop(fn () => Parcel::query()->where('order_id', $one->id)->count()));
    }

    public function test_what_is_typed_for_a_batch_is_looked_at(): void
    {
        $account = $this->account();
        $order = $this->order();
        foreach ([
            'rows' => ['rows' => []], 'rows.0.weight' => ['rows' => [$this->row($order, 0)]], 'rows.1.order' => ['rows' => [$this->row($order), $this->row($order)]],
            'rows.0.area.id' => ['rows' => [$this->row($order) + ['area' => ['id' => '1; drop', 'name' => 'x']]]],
        ] as $field => $typed) {
            $this->post(self::AT.'/couriers/book', ['account' => $account->id] + $typed)->assertSessionHasErrors($field);
        }
        $this->post(self::AT.'/couriers/book', ['account' => $account->id, 'rows' => array_fill(0, 51, $this->row($order))])->assertSessionHasErrors('rows');
        $this->assertNull($this->parcel($order));
        // Rubbish in the address of the page is nothing at all.
        $this->get(self::AT.'/couriers?sent=abc,-1,99999999999999999999&tab[]=x')->assertOk()->assertInertia(fn (Page $page) => $page->where('batch', null)->where('tab', 'book'));
    }

    public function test_an_order_shows_its_parcel_to_each_as_much_as_they_need(): void
    {
        $this->account();
        $order = $this->order();
        $this->get(self::AT."/orders/$order->id")->assertInertia(fn (Page $page) => $page->where('courier.parcel', null)->where('courier.may_book', true)->has('courier.accounts', 1)->missing('courier.accounts.0.keys'));
        $parcel = $this->booked($order);
        $this->get(self::AT."/orders/$order->id")->assertInertia(fn (Page $page) => $page
            ->where('courier.parcel.code', $parcel->code)->where('courier.parcel.cancel', 'phone')->where('courier.parcel.follow', "https://steadfast.com.bd/t/$parcel->code")->where('courier.may_book', false));

        // The code in the hand finds the order, in any case of letters.
        $this->get(self::AT.'/orders?q='.strtolower((string) $parcel->code))->assertInertia(fn (Page $page) => $page->has('rows', 1)->where('rows.0.id', $order->id));

        $this->seat($this->mine, $packer = $this->person('+8801712000002', 'Rafi'), Role::Packer);
        $this->actingAs($packer);
        $this->get(self::AT."/orders/$order->id")->assertInertia(fn (Page $page) => $page->where('courier.parcel.code', $parcel->code)->missing('courier.parcel.charge')->missing('courier.parcel.ref')->where('courier.accounts', [])->missing('courier.may_book'));
        $this->get(self::AT."/orders/print?paper=label&ids=$order->id")->assertOk()->assertSee((string) $parcel->code)->assertSee('Steadfast');
        foreach (['/couriers', '/couriers/accounts', '/couriers/areas?account=1&q=dha'] as $page) {
            $this->get(self::AT.$page)->assertForbidden();
        }
        foreach (["/parcels/$parcel->id/cancel", "/parcels/$parcel->id/settle", "/parcels/$parcel->id/looked", "/orders/$order->id/parcel", "/orders/$order->id/parcel/by-hand", '/couriers/book', '/couriers/accounts/steadfast'] as $page) {
            $this->post(self::AT.$page)->assertForbidden();
        }
    }

    public function test_somebody_who_books_does_not_get_to_the_keys(): void
    {
        $this->account();
        $member = $this->seat($this->mine, $packer = $this->person('+8801712000002', 'Rafi'), Role::Packer);
        $this->inShop(fn () => $member->adjustments()->create(['permission' => Permission::Couriers, 'allowed' => true]));
        $order = $this->order();
        $this->actingAs($packer);

        $this->get(self::AT.'/couriers')->assertOk()->assertInertia(fn (Page $page) => $page->where('opens_orders', false)->has('orders', 1))->assertDontSee('very-secret')->assertDontSee('knock-knock');
        $this->get(self::AT."/orders/$order->id")->assertInertia(fn (Page $page) => $page->where('courier.may_book', true));
        $this->get(self::AT.'/couriers/accounts')->assertForbidden();
        $this->delete(self::AT.'/couriers/accounts/steadfast')->assertForbidden();

        // What this page does not show is not told by trying its number either.
        $account = $this->inShop(fn () => CourierAccount::query()->firstOrFail());
        foreach ([OrderState::New, OrderState::Sent, OrderState::Delivered] as $state) {
            $hidden = $this->order($state);
            $said = function (int $id) use ($account): array {
                $this->post(self::AT.'/couriers/book', ['account' => $account->id, 'rows' => [['order' => $id, 'seen' => 1, 'weight' => 500]]])->assertSessionHasNoErrors();

                return array_diff_key((array) data_get(session()->all(), 'not_started.0'), ['order' => 0]);
            };
            $this->assertSame(['number' => null, 'name' => '', 'why' => __('orders.not_to_pack', [], 'bn')], $said(987654));
            $this->assertSame($said(987654), $said($hidden->id), $state->value);
            $this->post(self::AT."/orders/$hidden->id/parcel", ['account' => $account->id, 'seen' => 1, 'weight' => 500])->assertNotFound();
            $this->post(self::AT."/orders/$hidden->id/parcel/by-hand", ['seen' => 1, 'courier' => 'Sundarban', 'code' => 'SB-1'])->assertNotFound();
        }
        $tried = $this->order();
        $this->post(self::AT."/orders/$tried->id/parcel", ['account' => $account->id, 'seen' => $tried->version, 'weight' => 500])->assertSessionHasNoErrors();
        $parcel = $this->parcel($tried);
        $this->inShop(fn () => app(KeepAnswer::class)->failed((int) $parcel?->id, new CourierFailed('refused')));
        $this->get(self::AT."/couriers?sent={$parcel?->id}")->assertInertia(fn (Page $page) => $page->has('batch.stopped', 1));
        $this->inShop(fn () => app(MoveOrder::class)($tried->id, OrderState::Cancelled, $tried->version, true));
        $this->get(self::AT."/couriers?sent={$parcel?->id}")->assertInertia(fn (Page $page) => $page->has('batch.stopped', 0));
        $this->get(self::AT)->assertInertia(fn (Page $page) => $page->where('work.look', 0));
    }

    public function test_what_needs_a_person_waits_until_somebody_has_looked(): void
    {
        $this->account();
        $held = $this->booked($this->order(), Phase::Held);
        $this->booked($this->order());
        $this->get(self::AT)->assertInertia(fn (Page $page) => $page->where('work.look', 1));
        $this->get(self::AT.'/couriers?tab=look')->assertInertia(fn (Page $page) => $page->has('parcels', 1)->where('parcels.0.id', $held->id)->where('parcels.0.look', true)->where('counts.away', 2));

        $this->post(self::AT."/parcels/$held->id/looked")->assertRedirect();
        $this->get(self::AT.'/couriers?tab=look')->assertInertia(fn (Page $page) => $page->has('parcels', 0)->where('counts.look', 0));
        // The same news again is no news. Other news is.
        $this->inShop(fn () => app(KeepAnswer::class)->said($held->id, new Said('hold', Phase::Held), now()->addMinute()));
        $this->get(self::AT.'/couriers?tab=look')->assertInertia(fn (Page $page) => $page->has('parcels', 0));
        $this->inShop(fn () => app(KeepAnswer::class)->said($held->id, new Said('lost', Phase::Lost), now()->addMinutes(2)));
        $this->get(self::AT.'/couriers?tab=look')->assertInertia(fn (Page $page) => $page->has('parcels', 1)->where('parcels.0.phase', 'lost'));
        // One that ended while the page was open.
        $this->inShop(fn () => Parcel::query()->whereKey($held->id)->update(['state' => 'cancelled']));
        $this->post(self::AT."/parcels/$held->id/looked")->assertRedirect();
    }

    public function test_the_lists_open_with_many_parcels(): void
    {
        $this->account();
        foreach ([Phase::Moving, Phase::Moving, Phase::Held, Phase::Held] as $phase) {
            $this->booked($this->order(), $phase);
        }
        foreach (['away' => 4, 'look' => 2] as $tab => $count) {
            $this->get(self::AT."/couriers?tab=$tab")->assertOk()->assertInertia(fn (Page $page) => $page->has('parcels', $count));
        }
    }

    public function test_who_books_next_is_told_of_a_parcel_that_was_ended(): void
    {
        $this->account();
        $order = $this->order();
        $parcel = $this->booked($order);
        $this->inShop(fn () => $parcel->update(['phase' => Phase::Unknown]));
        $this->inShop(fn () => app(KeepAnswer::class)->gone($parcel->id));
        $told = __('couriers.why.ended', ['courier' => 'Steadfast', 'code' => $parcel->code]);
        $this->assertStringContainsString((string) $parcel->code, $told);

        $manager = User::query()->create(['phone' => '+8801712000077', 'name' => 'Rafi', 'locale' => 'bn'])->refresh();
        $this->seat($this->mine, $manager, Role::Manager);
        $this->actingAs($manager);
        // With a reason beside it the page does not choose it by itself.
        $this->get(self::AT.'/couriers')->assertInertia(fn (Page $page) => $page->where('orders.0.why', $told));
        $this->get(self::AT."/orders/$order->id")->assertInertia(fn (Page $page) => $page->where('courier.before', $told)->where('courier.may_book', true));

        // It stays the thing to know, also after another try that failed.
        $this->post(self::AT."/orders/$order->id/parcel", ['account' => $parcel->account_id, 'seen' => $order->version, 'weight' => 500])->assertSessionHasNoErrors();
        $this->inShop(fn () => app(KeepAnswer::class)->failed((int) $this->parcel($order)?->id, new CourierFailed('away')));
        $this->get(self::AT.'/couriers')->assertInertia(fn (Page $page) => $page->where('orders.0.why', $told));
    }

    public function test_an_unsure_parcel_is_settled_by_a_person(): void
    {
        $this->account();
        // The practice courier never heard of the last one.
        [$first, $second, $third] = [$this->order(), $this->order(), $this->order(phone: '+8801819336213')];
        $taken = $this->booked($first);
        $unsure = [];
        foreach ([$second, $third] as $order) {
            $this->post(self::AT."/orders/$order->id/parcel", ['account' => $taken->account_id, 'seen' => $order->version, 'weight' => 500]);
            $unsure[] = $parcel = $this->parcel($order);
            $this->inShop(fn () => app(KeepAnswer::class)->failed((int) $parcel?->id, new CourierFailed('unsure')));
        }
        $at = self::AT.'/parcels/'.$unsure[0]?->id.'/settle';
        $this->get(self::AT."/orders/$second->id")->assertInertia(fn (Page $page) => $page->where('courier.parcel.settle', true)->where('courier.parcel.ref', $unsure[0]?->ref)->where('courier.may_book', false));

        $this->post($at, ['there' => true])->assertSessionHasErrors('code');
        $this->post($at, ['there' => true, 'code' => '<b>'])->assertSessionHasErrors('code');
        $this->post($at, ['there' => true, 'code' => $taken->outside_id])->assertSessionHasErrors('code');
        $this->post($at, ['there' => true, 'code' => 'C-900'])->assertSessionHasNoErrors();
        $this->assertSame(['booked', 'C-900'], [$this->parcel($second)?->state, $this->parcel($second)?->code]);

        $not = fn () => $this->post(self::AT.'/parcels/'.$unsure[1]?->id.'/settle', ['there' => false]);
        $not()->assertSessionHasErrors(['parcel' => __('couriers.refused.early')]);
        $this->travel(11)->minutes();
        $not()->assertSessionHasNoErrors();
        $this->assertSame('refused', $unsure[1]?->refresh()->state);
        $this->get(self::AT."/orders/$third->id")->assertInertia(fn (Page $page) => $page->where('courier.may_book', true)->where('courier.parcel.state', 'refused'));
    }

    public function test_a_booking_is_taken_back_and_a_code_can_be_typed(): void
    {
        $this->account();
        $order = $this->order();
        $parcel = $this->booked($order);
        // This courier cannot be told from here: only after the seller has phoned.
        $this->post(self::AT."/parcels/$parcel->id/cancel")->assertSessionHasErrors('seen');
        $this->post(self::AT."/parcels/$parcel->id/cancel", ['phoned' => true])->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $parcel->refresh()->state);

        $by = self::AT."/orders/$order->id/parcel/by-hand";
        $this->post($by, ['seen' => $order->version, 'courier' => 'Sundarban', 'code' => 'বরগুনা'])->assertSessionHasErrors('code');
        $this->post($by, ['seen' => $order->version, 'courier' => 'Sundarban', 'code' => 'SB-77'])->assertSessionHasNoErrors();
        $this->get(self::AT."/orders/$order->id")->assertInertia(fn (Page $page) => $page->where('courier.parcel.courier', 'Sundarban')->where('courier.parcel.by_hand', true)->where('courier.parcel.follow', null)->where('courier.parcel.cancel', 'here'));
        $this->post($by, ['seen' => $order->version, 'courier' => 'Sundarban', 'code' => 'SB-78'])->assertSessionHasErrors('parcel');
    }

    public function test_the_buyer_sees_courier_and_code_and_nothing_more(): void
    {
        $this->account();
        [$order, $waiting] = [$this->order(), $this->order()];
        $parcel = $this->booked($order, Phase::Moving);
        $at = 'http://rongdhonu.'.config('poshora.shop_domain').'/o/';
        $this->get($at.$waiting->token)->assertOk()->assertDontSee('Steadfast');
        $this->get($at.$order->token)->assertOk()->assertSee('Steadfast')->assertSee((string) $parcel->code)->assertSee("https://steadfast.com.bd/t/$parcel->code", false)->assertDontSee($parcel->ref)->assertDontSee('60.00');
    }

    public function test_nobody_reaches_the_parcels_of_another_shop(): void
    {
        $account = $this->account();
        $order = $this->order();
        $parcel = $this->booked($order);
        $this->shop($other = $this->person('+8801712000009', 'Other'), 'other');
        $this->actingAs($other);

        foreach (["/parcels/$parcel->id/cancel", "/parcels/$parcel->id/settle", "/parcels/$parcel->id/looked"] as $path) {
            $this->post("/s/other$path", ['phoned' => true, 'there' => false])->assertNotFound();
            $this->post(self::AT.$path, ['phoned' => true, 'there' => false])->assertNotFound();
        }
        $this->post('/s/other/couriers/book', ['account' => $account->id, 'rows' => [$this->row($order)]])->assertNotFound();
        $this->get("/s/other/couriers/areas?account=$account->id&q=dhaka")->assertNotFound();
        $this->get("/s/other/couriers?sent=$parcel->id")->assertInertia(fn (Page $page) => $page->where('batch.booked', 0)->where('batch.stopped', []));
        $this->get('/s/other/orders?q='.$parcel->code)->assertInertia(fn (Page $page) => $page->has('rows', 0));
        $this->assertSame('booked', $this->parcel($order)?->state);
    }

    public function test_areas_are_asked_for_the_courier_that_wants_one(): void
    {
        $account = $this->account(CourierName::Redx, '101');
        $this->getJson(self::AT."/couriers/areas?account=$account->id&q=Barguna")->assertOk()->assertJsonPath('areas.0.name', 'Barguna Sadar');
        $this->getJson(self::AT."/couriers/areas?account=$account->id&q=B")->assertUnprocessable();
    }
}
