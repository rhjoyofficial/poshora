<?php

namespace Tests\Feature;

use App\Modules\Accounts\Models\User;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\Variant;
use App\Modules\Couriers\Actions\CancelParcel;
use App\Modules\Couriers\Actions\KeepAnswer;
use App\Modules\Couriers\Actions\NotThere;
use App\Modules\Couriers\Actions\SaveAccount;
use App\Modules\Couriers\Actions\StartParcel;
use App\Modules\Couriers\CourierDesk;
use App\Modules\Couriers\CourierFailed;
use App\Modules\Couriers\Enums\CourierName;
use App\Modules\Couriers\Enums\Phase;
use App\Modules\Couriers\Http\ParcelView;
use App\Modules\Couriers\Jobs\AskParcel;
use App\Modules\Couriers\Jobs\SendParcel;
use App\Modules\Couriers\Models\CourierAccount;
use App\Modules\Couriers\Models\CourierMessage;
use App\Modules\Couriers\Models\Parcel;
use App\Modules\Couriers\ParcelRefused;
use App\Modules\Couriers\Said;
use App\Modules\Couriers\Weight;
use App\Modules\Messages\Jobs\SendText;
use App\Modules\Orders\Actions\MoveOrder;
use App\Modules\Orders\Actions\TakePayment;
use App\Modules\Orders\Actions\WriteOrder;
use App\Modules\Orders\Basket;
use App\Modules\Orders\Buyer;
use App\Modules\Orders\Enums\OrderState;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\OrderRefused;
use App\Modules\Orders\StaffOrder;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Shops\Models\Shop;
use App\Modules\Stock\Enums\Kind;
use App\Modules\Stock\Models\Level;
use App\Modules\Stock\StockBook;
use App\Support\Tenancy\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

final class CourierTest extends TestCase
{
    public function test_somebody_works_on_the_queue_of_the_couriers(): void
    {
        foreach ([new AskParcel(1, 1)->queue, new SendText(1, 1)->queue] as $queue) {
            $this->assertMatchesRegularExpression("/queue:work .*--queue=\S*$queue\b/", (string) file_get_contents(base_path('compose.yaml')));
        }
    }

    private User $owner;

    private Shop $shop;

    private Variant $sari;

    private int $number = 1424107;

    private const KEYS = [
        'steadfast' => ['api_key' => 'key-abcd', 'secret_key' => 'secret-1'],
        'pathao' => ['client_id' => 'id-wxyz', 'client_secret' => 'cs', 'username' => 'a@b.c', 'password' => 'pw'],
        'redx' => ['token' => 'Bearer jwt-7788'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->owner = $this->person();
        $this->shop = $this->shop($this->owner);
        app(Tenant::class)->actAs($this->owner->id);
        app(Tenant::class)->enter($this->shop);
        $this->shop->update(['status' => 'live']);
        ShopFront::mine()->update(['delivery_dhaka' => 7000, 'delivery_outside' => 13000]);
        $product = Product::query()->create(['name' => 'Sari', 'status' => 'live']);
        $this->sari = Variant::query()->create(['product_id' => $product->id, 'price' => 100000]);
        app(StockBook::class)->move($this->sari->id, Kind::Opening, 20);
    }

    private function account(CourierName $courier = CourierName::Steadfast): CourierAccount
    {
        // A shop has one account at each courier.
        $kept = CourierAccount::query()->where('courier', $courier)->first();
        if ($kept !== null) {
            return $kept;
        }
        $door = bin2hex(random_bytes(20));

        return CourierAccount::query()->create([
            'courier' => $courier, 'keys' => self::KEYS[$courier->value], 'key_end' => 'abcd', 'place' => $courier->needsPlace() ? '101' : null,
            'door' => $door, 'door_hash' => hash('sha256', $door), 'door_secret' => 'knock-knock',
        ])->refresh();
    }

    private function order(OrderState $state = OrderState::Packed, int $lowered = 0): Order
    {
        $order = app(WriteOrder::class)->take(new StaffOrder(new Buyer('Labonee', '+8801819336200', 'House 14, Road 3', 'dhaka'), Basket::of([$this->sari->id => 1]), null, $lowered, 107000 - $lowered), 'hand', (string) Str::uuid());
        foreach ([OrderState::Confirmed, OrderState::Packed] as $to) {
            if ($order->state !== $state) {
                $order = app(MoveOrder::class)($order->id, $to, $order->version, true);
            }
        }

        return $order;
    }

    private function start(?Order $order = null, ?CourierAccount $account = null): Parcel
    {
        $order ??= $this->order();

        return app(StartParcel::class)($order->id, $order->version, $account ?? $this->account());
    }

    private function send(Parcel $parcel): Parcel
    {
        $this->work(new SendParcel($this->shop->id, $parcel->id));

        return $parcel->refresh();
    }

    private function ask(Parcel $parcel): Parcel
    {
        $this->work(new AskParcel($this->shop->id, $parcel->id));

        return $parcel->refresh();
    }

    private function work(SendParcel|AskParcel $job): void
    {
        app(Tenant::class)->forget();
        $job->handle(app(Tenant::class), app(CourierDesk::class), app(KeepAnswer::class));
        app(Tenant::class)->enter($this->shop);
        app(Tenant::class)->actAs($this->owner->id);
    }

    /**
     * @param  array<string, mixed>  $more
     * @return array<string, mixed>
     */
    private function taken(array $more = []): array
    {
        return ['status' => 200, 'consignment' => ['consignment_id' => 1424107, 'tracking_code' => '15BAEB8A', 'status' => 'in_review', ...$more]];
    }

    private function booked(?Order $order = null): Parcel
    {
        $parcel = $this->start($order);
        // Every parcel gets its own number, as with a true courier.
        Http::fake(['*/create_order' => fn () => Http::response($this->taken(['consignment_id' => $this->number++]))]);

        return $this->send($parcel);
    }

    private function says(string $status): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['*/status_by_*' => Http::response(['status' => 200, 'delivery_status' => $status])]);
    }

    public function test_a_parcel_is_booked_with_what_the_order_says(): void
    {
        $parcel = $this->booked();

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://portal.packzy.com/api/v1/create_order'
            && $request->hasHeader('Api-Key', 'key-abcd') && $request->hasHeader('Secret-Key', 'secret-1')
            && $request['invoice'] === $parcel->ref && $request['cod_amount'] === 1070 && $request['recipient_phone'] === '01819336200'
            && $request['item_description'] === 'Sari x1');
        $this->assertSame(['booked', '1424107', '15BAEB8A', 107000, Phase::Waiting], [$parcel->state, $parcel->outside_id, $parcel->code, $parcel->collect, $parcel->phase]);
        $this->assertSame(OrderState::Packed, $parcel->order->state);
        $this->assertContains('booked', $parcel->order->events->pluck('kind')->all());
    }

    public function test_the_same_job_given_out_again_does_not_book_again(): void
    {
        $parcel = $this->booked();
        $this->send($parcel);

        Http::assertSentCount(1);
    }

    public function test_an_order_has_one_parcel_at_a_time(): void
    {
        $account = $this->account();
        $order = $this->order();
        $this->start($order, $account);

        $this->assertRefused('has_one', fn () => $this->start($order, $account));
        $this->assertDatabaseSays('23505', fn () => Parcel::query()->create(['order_id' => $order->id, 'account_id' => $account->id, 'courier' => 'steadfast', 'ref' => 'other']));
    }

    public function test_the_amount_comes_from_the_order_and_not_from_the_caller(): void
    {
        $order = $this->order();
        app(TakePayment::class)($order->id, 7000, 'bkash', null, (string) Str::uuid());
        $parcel = $this->start($order->refresh());

        $this->assertSame(100000, $parcel->collect);
        $this->assertDatabaseSays('42501', fn () => DB::table('parcels')->where('id', $parcel->id)->update(['collect' => 1]));
    }

    public function test_only_an_order_that_is_ready_can_go(): void
    {
        $account = $this->account();
        $new = $this->order(OrderState::New);

        $this->assertRefused('step', fn () => $this->start($new, $account));
        $this->assertDatabaseSays('PS006', fn () => Parcel::query()->create(['order_id' => $new->id, 'account_id' => $account->id, 'courier' => 'steadfast', 'ref' => 'x']));
        $order = $this->order();
        $this->assertRefused('old_page', fn () => app(StartParcel::class)($order->id, $order->version - 1, $account));
        $this->assertRefused('poisha', fn () => $this->start($this->order(OrderState::Packed, 50), $account));
        $account->update(['state' => 'refused']);
        $this->assertRefused('keys', fn () => $this->start($order, $account));
    }

    public function test_a_no_ends_the_try_and_a_new_one_gets_a_new_name(): void
    {
        $account = $this->account();
        $first = $this->start($order = $this->order(), $account);
        Http::fake(['*' => Http::response(['status' => 422, 'errors' => ['recipient_phone' => ['01819336200 is wrong']]], 422)]);
        $first = $this->send($first);

        $this->assertSame(['refused', 'refused,phone'], [$first->state, $first->reason]);
        $second = $this->start($order->refresh(), $account);
        $this->assertNotSame($first->ref, $second->ref);
    }

    public function test_a_number_that_another_parcel_already_has_is_not_believed(): void
    {
        $first = $this->booked();
        $this->number--;
        $second = $this->booked();

        $this->assertSame(['booked', '1424107'], [$first->refresh()->state, $first->outside_id]);
        $this->assertSame(['unsure', null], [$second->state, $second->outside_id]);
    }

    public function test_wrong_keys_stop_every_later_call(): void
    {
        $account = $this->account();
        [$one, $two] = [$this->start(null, $account), $this->start(null, $account)];
        Http::fake(['*' => Http::response([], 401)]);

        $this->assertSame('refused', $this->send($one)->state);
        $this->assertSame(['refused', 'keys'], [$this->send($two)->state, $two->reason]);
        Http::assertSentCount(1);
        $this->assertSame('refused', $account->refresh()->state);
        $this->assertRefused('keys', fn () => $this->start(null, $account));
    }

    public function test_a_guard_at_their_gate_stops_one_parcel_and_not_the_account(): void
    {
        // Their firewall dislikes something in one buyer's address. The keys are fine.
        $account = $this->account();
        [$odd, $good] = [$this->start(null, $account), $this->start(null, $account)];
        Http::fake(['*/create_order' => Http::sequence()->push('<html>Forbidden</html>', 403)->push($this->taken()), '*/get_balance' => Http::response(['status' => 200])]);

        $this->assertSame(['refused', 'refused'], [$this->send($odd)->state, $odd->reason]);
        $this->assertSame('ready', $account->refresh()->state);
        $this->assertSame('booked', $this->send($good)->state);

        Http::swap(new Factory);
        Http::fake(['*/get_balance' => Http::response(['status' => 200]), '*' => Http::response('<html>Forbidden</html>', 403)]);
        $this->assertSame(['booked', Phase::Waiting], [$this->ask($good)->state, $good->phase]);
        $this->assertSame('ready', $account->refresh()->state);
    }

    /** @param array<string, int> $codes */
    #[DataProvider('turnedAway')]
    public function test_keys_that_are_turned_away_everywhere_stop_the_account(CourierName $courier, array $codes, int $calls): void
    {
        $account = $this->account($courier);
        [$one, $two] = [$this->start(null, $account), $this->start(null, $account)];
        Http::fake([...array_map(fn (int $code) => Http::response($code === 200 ? ['access_token' => 't', 'expires_in' => 3600] : 'no', $code), $codes), '*' => Http::response('no', 403)]);

        $this->assertSame(['refused', 'keys'], [$this->send($one)->state, $one->reason]);
        $this->assertSame('refused', $account->refresh()->state);
        $this->assertSame(['refused', 'keys'], [$this->send($two)->state, $two->reason]);
        Http::assertSentCount($calls);
    }

    /** @return array<string, array{CourierName, array<string, int>, int}> */
    public static function turnedAway(): array
    {
        return [
            'steadfast' => [CourierName::Steadfast, [], 2],
            'pathao, no pass is given' => [CourierName::Pathao, ['*/issue-token' => 403], 1],
            'pathao, the pass opens nothing' => [CourierName::Pathao, ['*/issue-token' => 200], 4],
        ];
    }

    public function test_silence_is_not_a_no(): void
    {
        $parcel = $this->start();
        Http::fake(['*/create_order' => fn () => throw new ConnectionException('timed out')]);
        $parcel = $this->send($parcel);

        $this->assertSame('unsure', $parcel->state);
        // It still counts as being out there.
        $this->assertRefused('has_one', fn () => app(StartParcel::class)($parcel->order_id, $parcel->order->version, $this->accountOf($parcel)));

        $this->says('pending');
        $parcel = $this->ask($parcel);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), "/status_by_invoice/$parcel->ref"));
        $this->assertSame(['booked', null, Phase::Moving], [$parcel->state, $parcel->code, $parcel->phase]);
        $this->assertSame(OrderState::Sent, $parcel->order->refresh()->state);
    }

    public function test_a_parcel_they_do_not_know_is_given_up_only_after_ten_minutes(): void
    {
        $parcel = $this->start();
        Http::fake(['*/create_order' => Http::response('<html>', 502), '*/status_by_invoice/*' => Http::response([], 404)]);
        $this->assertSame('unsure', $this->send($parcel)->state);

        $this->assertSame('unsure', $this->ask($parcel)->state);
        $this->travel(11)->minutes();
        $this->assertSame(['refused', 'not_taken'], [$this->ask($parcel)->state, $parcel->reason]);
    }

    public function test_the_ten_minutes_begin_with_the_call_and_not_with_the_tap(): void
    {
        $parcel = $this->start();
        Http::fake(['*/create_order' => Http::response('<html>', 502), '*/status_by_invoice/*' => Http::response([], 404)]);
        // The queue was far behind.
        $this->travel(10)->minutes();
        $this->assertSame('unsure', $this->send($parcel)->state);
        $this->assertSame('unsure', $this->ask($parcel)->state);
        $this->assertRefused('has_one', fn () => app(StartParcel::class)($parcel->order_id, $parcel->order->version, $this->accountOf($parcel)));

        $this->travel(11)->minutes();
        $this->assertSame('refused', $this->ask($parcel)->state);
        Http::assertSentCount(3);
    }

    public function test_a_call_that_began_late_is_not_given_up_while_it_runs(): void
    {
        $parcel = $this->start();
        $this->travel(9)->minutes();
        DB::table('parcels')->where('id', $parcel->id)->update(['asked' => 1, 'called_at' => now()]);
        $this->travel(2)->minutes();

        $this->assertSame('booking', $this->ask($parcel)->state);
        $this->assertEqualsWithDelta(8, now()->diffInMinutes($parcel->next_ask_at), 0.1);
        $this->travel(8)->minutes();
        $this->assertSame('unsure', $this->ask($parcel)->state);
    }

    public function test_an_account_that_does_not_know_our_parcels_is_not_taken(): void
    {
        $parcel = $this->booked();
        $knows = function (int $status): void {
            Http::swap(new Factory);
            Http::fake(['*/get_balance' => Http::response(['status' => 200]), '*/status_by_*' => Http::response(['status' => $status, 'delivery_status' => 'in_review'], $status)]);
        };
        $change = fn () => app(SaveAccount::class)->keys(CourierName::Steadfast, ['api_key' => 'other-9999', 'secret_key' => 's']);

        $knows(404);
        try {
            $change();
            $this->fail('Another account was taken.');
        } catch (CourierFailed $e) {
            $this->assertSame('other', $e->why);
        }
        $this->assertSame('abcd', $this->accountOf($parcel)->refresh()->key_end);

        // New keys of the same account are fine, and so is another one once nothing is out.
        $knows(200);
        $change();
        $this->assertSame('9999', $this->accountOf($parcel)->refresh()->key_end);
        app(KeepAnswer::class)->letGo($parcel->id);
        $knows(404);
        $change();
    }

    public function test_after_other_keys_a_lost_parcel_is_settled_by_a_person(): void
    {
        $parcel = $this->start();
        Http::fake(['*/create_order' => Http::response('<html>', 502), '*/status_by_*' => Http::response([], 404), '*/get_balance' => Http::response(['status' => 200])]);
        $this->send($parcel);
        app(SaveAccount::class)->keys(CourierName::Steadfast, ['api_key' => 'other-9999', 'secret_key' => 's']);
        $this->travel(30)->minutes();

        $this->assertSame(['unsure', null], [$this->ask($parcel)->state, $parcel->next_ask_at]);
        $this->assertSame([$parcel->id], Parcel::query()->forAPerson()->pluck('id')->all());
        app(NotThere::class)($parcel->refresh());
        $this->assertSame('refused', $parcel->refresh()->state);
    }

    public function test_a_code_for_the_buyer_is_not_taken_for_the_number_of_the_courier(): void
    {
        $settled = function (string $code): Parcel {
            $parcel = $this->start();
            Http::fake(['*/create_order' => Http::response('<html>', 502)]);
            $this->send($parcel);
            app(KeepAnswer::class)->settle($parcel->id, $code);
            $this->says('pending');

            return $this->ask($parcel);
        };
        $parcel = $settled('SFR99ABC');
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), "/status_by_invoice/$parcel->ref"));
        $this->assertSame(['SFR99ABC', Phase::Moving], [$parcel->code, $parcel->phase]);
        $this->assertParcelRefused('code_used', fn () => $settled('SFR99ABC'));

        Parcel::query()->alive()->where('state', 'unsure')->update(['state' => 'refused']);
        $settled('1424199');
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/status_by_cid/1424199'));
    }

    public function test_an_answer_without_a_number_is_not_sure(): void
    {
        $parcel = $this->start();
        Http::fake(['*' => Http::response(['status' => 200, 'message' => 'ok'])]);

        $this->assertSame('unsure', $this->send($parcel)->state);
    }

    public function test_a_worker_that_died_leaves_a_question_and_not_a_second_parcel(): void
    {
        $called = $this->start();
        DB::table('parcels')->where('id', $called->id)->update(['asked' => 1]);
        $never = $this->start(null, $called->account);
        $this->assertSame('booking', $this->ask($called)->state);

        $this->travel(10)->minutes();
        $this->assertSame('unsure', $this->ask($called)->state);
        $this->assertSame(['refused', 'away'], [$this->ask($never)->state, $never->reason]);
        // The late job finds nothing to do any more.
        $this->send($never);
        Http::assertNothingSent();
    }

    public function test_the_seller_settles_what_a_courier_cannot_tell(): void
    {
        $parcel = $this->start(null, $this->account(CourierName::Pathao));
        Http::fake(['*/issue-token' => Http::response(['access_token' => 't', 'expires_in' => 3600]), '*/orders' => fn () => throw new ConnectionException('x')]);
        $this->assertSame(['unsure', null], [$this->send($parcel)->state, $parcel->next_ask_at]);

        app(KeepAnswer::class)->settle($parcel->id, 'DL121224VS8TTJ');
        $this->assertSame(['booked', 'DL121224VS8TTJ'], [$parcel->refresh()->state, $parcel->outside_id]);
        // Only a question can be settled.
        $this->assertParcelRefused('step', fn () => app(NotThere::class)($parcel->refresh()));
        $this->assertParcelRefused('step', fn () => app(KeepAnswer::class)->settle($parcel->id, 'DL1'));
        $this->assertSame('booked', $parcel->refresh()->state);
    }

    public function test_a_no_of_the_seller_is_checked_where_the_courier_can_be_asked(): void
    {
        $steadfast = function (int $status, string $said = 'in_review'): void {
            Http::swap(new Factory);
            Http::fake(['*/get_balance' => Http::response(['status' => 200], $status === 401 ? 401 : 200), '*/status_by_*' => Http::response(['status' => $status, 'delivery_status' => $said], $status)]);
        };
        $lost = function (): Parcel {
            $parcel = $this->start();
            Http::swap(new Factory);
            Http::fake(['*/create_order' => fn () => throw new ConnectionException('timed out')]);

            return $this->send($parcel);
        };
        $no = fn (Parcel $parcel) => $this->actingAs($this->owner)->from('/s/rongdhonu/couriers')->post("/s/rongdhonu/parcels/$parcel->id/settle", ['there' => false]);

        $parcel = $lost();
        $steadfast(200);
        $no($parcel)->assertSessionHasErrors(['parcel' => __('couriers.refused.is_there')]);
        $this->assertSame('booked', $parcel->refresh()->state);

        $parcel = $lost();
        $steadfast(404);
        $no($parcel)->assertSessionHasErrors(['parcel' => __('couriers.refused.early')]);
        $steadfast(503);
        $no($parcel)->assertSessionHasErrors(['parcel' => __('couriers.refused.silent')]);
        $this->assertSame('unsure', $parcel->refresh()->state);
        $this->travel(11)->minutes();
        $steadfast(404);
        $no($parcel)->assertSessionHasNoErrors();
        $this->assertSame(['refused', 'not_taken'], [$parcel->refresh()->state, $parcel->reason]);

        // New keys since then: that this account does not have it is not their word about the parcel.
        $parcel = $lost();
        $this->travel(5)->minutes();
        $this->accountOf($parcel)->update(['keys_at' => now()]);
        $this->travel(6)->minutes();
        $steadfast(404);
        $no($parcel)->assertSessionHasNoErrors();
        $this->assertSame(['refused', 'looked_not_there'], [$parcel->refresh()->state, $parcel->reason]);

        // They never answer again, or our keys are dead: then the word of a person counts.
        $parcel = $lost();
        $this->travel(25)->hours();
        $steadfast(503);
        $no($parcel)->assertSessionHasNoErrors();
        $parcel = $lost();
        // Twice: the second time the account is shut and nobody can be asked.
        foreach ([401, 401] as $status) {
            $steadfast($status);
            $no($parcel)->assertSessionHasErrors(['parcel' => __('couriers.refused.early')]);
        }
        $this->travel(11)->minutes();
        $no($parcel)->assertSessionHasNoErrors();
        // They never confirmed it, so nobody reads that they did.
        $this->assertSame('looked_not_there', $parcel->refresh()->reason);
        $this->assertSame(['refused', 'refused'], [$parcel->refresh()->state, $this->accountOf($parcel)->refresh()->state]);
    }

    public function test_a_parcel_they_no_longer_know_is_corrected_or_ended(): void
    {
        $gone = function (): Parcel {
            $parcel = $this->booked();
            Http::swap(new Factory);
            Http::fake(['*/status_by_*' => Http::response([], 404)]);

            return $this->ask($parcel);
        };
        $parcel = $gone();
        $this->assertSame([true, true], [ParcelView::one($parcel)['end'], ParcelView::one($parcel)['recode']]);
        app(KeepAnswer::class)->settle($parcel->id, '1999999');
        $this->says('pending');
        $this->assertSame([Phase::Moving, '1999999', null], [$this->ask($parcel)->phase, $parcel->outside_id, $parcel->reason]);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/status_by_cid/1999999'));
        // On its way and heard of: nobody ends that.
        $this->assertFalse(ParcelView::one($parcel)['end']);
        $this->assertParcelRefused('step', fn () => app(NotThere::class)($parcel));

        $parcel = $gone();
        app(NotThere::class)($parcel);
        $this->assertSame('cancelled', $parcel->refresh()->state);
        $order = $parcel->order->refresh();
        $this->assertSame(OrderState::Packed, $order->state);
        $this->assertSame('booking', $this->start($order)->state);
        // Found again in the very moment it is given up.
        $parcel = $gone();
        $this->says('pending');
        $this->assertParcelRefused('is_there', fn () => app(NotThere::class)($parcel));
        $this->assertSame(['booked', Phase::Moving], [$parcel->refresh()->state, $parcel->phase]);
    }

    public function test_what_they_still_have_is_not_ended(): void
    {
        $parcel = $this->booked();
        $this->travel(1)->minutes();
        $this->says('teleported');
        $this->ask($parcel);
        $this->travel(1)->minutes();
        $this->assertParcelRefused('is_there', fn () => app(NotThere::class)($parcel->refresh()->load('account')));
        $this->assertSame('booked', $parcel->refresh()->state);
        // Lost is their own word for "we have it no more".
        $this->travel(1)->minutes();
        app(KeepAnswer::class)->said($parcel->id, new Said('lost', Phase::Lost), now());
        $this->accountOf($parcel)->update(['state' => 'refused']);
        app(NotThere::class)($parcel->refresh()->load('account'));
        $this->assertSame(['cancelled', 'ended'], [$parcel->refresh()->state, $parcel->reason]);
    }

    public function test_a_parcel_ended_by_mistake_gives_its_number_back(): void
    {
        $first = $this->booked();
        $number = (string) $first->outside_id;
        $first->update(['phase' => Phase::Unknown]);
        app(KeepAnswer::class)->gone($first->id);
        $next = $this->start($first->order->refresh());
        app(KeepAnswer::class)->failed($next->id, new CourierFailed('unsure'));
        app(KeepAnswer::class)->settle($next->id, $number);
        $this->assertSame([$number, null], [$next->refresh()->outside_id, $first->refresh()->outside_id]);
        $this->assertDatabaseSays('PS006', fn () => DB::table('parcels')->where('id', $first->id)->update(['outside_id' => null, 'state' => 'booked']));
        $this->assertDatabaseSays('PS006', fn () => DB::table('parcels')->where('id', $first->id)->update(['outside_id' => 'x']));

        // The same with the code for the buyer instead of the number: the number comes along.
        app(NotThere::class)($this->unknown($next)->load('account'));
        $last = $this->start($next->order->refresh());
        app(KeepAnswer::class)->failed($last->id, new CourierFailed('unsure'));
        app(KeepAnswer::class)->settle($last->id, 'SFR-SAME-ORDER');
        $this->assertSame([$number, 'SFR-SAME-ORDER', null], [$last->refresh()->outside_id, $last->code, $next->refresh()->outside_id]);

        $other = $this->start();
        app(KeepAnswer::class)->failed($other->id, new CourierFailed('unsure'));
        $this->assertParcelRefused('code_used', fn () => app(KeepAnswer::class)->settle($other->id, $number));
    }

    public function test_a_booking_that_was_dropped_can_be_ended_when_the_account_is_closed(): void
    {
        $parcel = $this->start();
        $this->travel(11)->minutes();
        $this->assertFalse($parcel->refresh()->load('account')->mayEnd());
        $this->accountOf($parcel)->update(['state' => 'refused']);
        app(NotThere::class)($parcel->refresh()->load('account'));
        $this->assertSame(['cancelled', 'ended'], [$parcel->refresh()->state, $parcel->reason]);
        app(MoveOrder::class)($parcel->order_id, OrderState::Cancelled, $parcel->order->refresh()->version);
        $this->assertSame(OrderState::Cancelled, $parcel->order->refresh()->state);

        $this->travelBack();
        $this->accountOf($parcel)->update(['state' => 'ready']);
        $young = $this->start(account: $this->accountOf($parcel));
        $this->accountOf($parcel)->update(['state' => 'refused']);
        $this->assertParcelRefused('step', fn () => app(NotThere::class)($young->load('account')));
    }

    public function test_a_closed_account_can_be_left_behind(): void
    {
        $parcel = $this->booked();
        $this->says('pending');
        $this->ask($parcel);
        $account = $this->accountOf($parcel);
        $this->assertFalse($parcel->refresh()->load('account')->mayEnd());
        $account->update(['state' => 'refused']);
        Http::swap(new Factory);
        Http::fake(['*/get_balance' => Http::response(['status' => 200]), '*/status_by_*' => Http::response([], 404)]);
        $new = fn () => app(SaveAccount::class)->keys(CourierName::Steadfast, ['api_key' => 'other-9999', 'secret_key' => 's']);
        try {
            $new();
            $this->fail('Another account was taken.');
        } catch (CourierFailed $e) {
            $this->assertSame('other', $e->why);
        }
        $this->assertFalse(app(SaveAccount::class)->forget($account));

        app(NotThere::class)($parcel->refresh()->load('account'));
        $this->assertSame(['cancelled', OrderState::Sent], [$parcel->refresh()->state, $parcel->order->refresh()->state]);
        $new();
        $this->assertSame(['ready', '9999'], [$account->refresh()->state, $account->key_end]);
    }

    public function test_a_parcel_without_their_number_speaks_for_its_account_too(): void
    {
        $parcel = $this->start();
        Http::fake(['*/create_order' => Http::response('<html>', 502)]);
        $this->send($parcel);
        app(KeepAnswer::class)->settle($parcel->id, 'SFR99ABC');
        $this->says('pending');
        $this->assertNull($this->ask($parcel)->outside_id);
        Http::swap(new Factory);
        Http::fake(['*/get_balance' => Http::response(['status' => 200]), '*/status_by_*' => Http::response([], 404)]);
        $this->expectExceptionObject(new CourierFailed('other'));
        app(SaveAccount::class)->keys(CourierName::Steadfast, ['api_key' => 'other-9999', 'secret_key' => 's']);
    }

    public function test_the_order_stands_still_while_the_courier_has_it(): void
    {
        $order = $this->order(OrderState::Confirmed);
        $parcel = $this->booked($order);
        $order->refresh();

        $change = new StaffOrder(new Buyer('Labonee', '+8801819336200', 'Another road', 'dhaka'), Basket::of([$this->sari->id => 1]), null, 0, 107000);
        foreach ([
            fn () => app(WriteOrder::class)->change($order->id, $order->version, $change),
            fn () => app(TakePayment::class)($order->id, 7000, 'cash', null, (string) Str::uuid()),
            fn () => app(MoveOrder::class)($order->id, OrderState::Cancelled, $order->version),
        ] as $work) {
            try {
                DB::transaction($work);
                $this->fail('It was changed.');
            } catch (OrderRefused $e) {
                $this->assertSame('parcel', $e->reason);
            }
        }
        $this->assertDatabaseSays('PS008', fn () => DB::table('orders')->where('id', $order->id)->update(['address' => 'x']));
        $this->assertDatabaseSays('PS008', fn () => DB::table('order_lines')->where('order_id', $order->id)->update(['quantity' => 2]));

        app(KeepAnswer::class)->letGo($parcel->id);
        $this->assertSame('Another road', app(WriteOrder::class)->change($order->id, $order->version, $change)->address);
    }

    public function test_the_order_follows_the_courier(): void
    {
        $parcel = $this->booked($this->order(OrderState::Confirmed));
        foreach (['in_review' => OrderState::Confirmed, 'pending' => OrderState::Sent, 'delivered_approval_pending' => OrderState::Sent, 'delivered' => OrderState::Delivered] as $word => $state) {
            $this->travel(1)->minutes();
            $this->says($word);
            $this->assertSame($state, $this->ask($parcel)->order->refresh()->state, $word);
        }

        $this->assertNull($parcel->next_ask_at);
        $this->assertSame(19, Level::query()->where('variant_id', $this->sari->id)->value('on_hand'));
    }

    public function test_what_comes_back_waits_for_a_look_and_what_never_left_is_let_go(): void
    {
        $gone = $this->booked();
        $here = $this->booked();
        $this->travel(1)->minutes();
        $this->says('pending');
        $this->ask($gone);
        $this->travel(1)->minutes();
        $this->says('cancelled');

        $this->assertSame(['booked', OrderState::Returned], [$this->ask($gone)->state, $gone->order->refresh()->state]);
        $this->assertSame(['cancelled', OrderState::Packed], [$this->ask($here)->state, $here->order->refresh()->state]);
        $this->assertSame(19, Level::query()->where('variant_id', $this->sari->id)->value('on_hand'));
    }

    public function test_a_word_nobody_knows_is_shown_and_changes_nothing(): void
    {
        $parcel = $this->booked();
        $this->travel(1)->minutes();
        $this->says('teleported');

        $this->assertSame(['teleported', Phase::Unknown, OrderState::Packed], [$this->ask($parcel)->said, $parcel->phase, $parcel->order->refresh()->state]);
        $this->assertTrue($parcel->phase->needsPerson());
    }

    public function test_an_older_answer_never_beats_a_newer_one(): void
    {
        $parcel = $this->booked();
        $this->travel(5)->minutes();
        $this->says('delivered');
        $this->ask($parcel);

        app(KeepAnswer::class)->said($parcel->id, new Said('pending', Phase::Moving), now()->subMinutes(3));
        $this->assertSame(Phase::Delivered, $parcel->refresh()->phase);
    }

    public function test_a_step_by_hand_is_shown_beside_the_couriers_word_and_not_undone(): void
    {
        $parcel = $this->booked();
        $this->travel(1)->minutes();
        $this->says('pending');
        $order = $this->ask($parcel)->order->refresh();
        app(MoveOrder::class)($order->id, OrderState::Returned, $order->version);
        $this->travel(1)->minutes();
        $this->says('delivered');

        $this->assertSame(['disagrees', OrderState::Returned], [$this->ask($parcel)->reason, $order->refresh()->state]);
    }

    public function test_taking_a_parcel_back(): void
    {
        $steadfast = $this->booked();
        $this->assertParcelRefused('step', fn () => app(CancelParcel::class)($steadfast));
        app(CancelParcel::class)($steadfast, calledThem: true);
        $this->assertSame('cancelled', $steadfast->refresh()->state);

        $pathao = $this->start(null, $this->account(CourierName::Pathao));
        Http::fake([
            '*/issue-token' => Http::response(['access_token' => 't', 'expires_in' => 3600]),
            '*/cancel' => Http::sequence()->push([], 500)->push(['code' => 200]),
            '*/orders' => Http::response(['code' => 200, 'data' => ['consignment_id' => 'DL1', 'order_status' => 'Pending', 'delivery_fee' => 80]]),
        ]);
        $this->assertSame(['booked', 8000], [$this->send($pathao)->state, $pathao->charge]);
        $this->assertParcelRefused('away', fn () => app(CancelParcel::class)($pathao));
        $this->assertSame('booked', $pathao->refresh()->state);
        app(CancelParcel::class)($pathao);
        $this->assertSame('cancelled', $pathao->refresh()->state);

        // By phone only where there is no other way.
        $second = $this->start(null, $this->account(CourierName::Pathao));
        Parcel::query()->whereKey($second->id)->update(['state' => 'booked', 'outside_id' => 'DL2']);
        $this->assertParcelRefused('step', fn () => app(CancelParcel::class)($second->refresh(), calledThem: true));
        // While we take it back, they say that it is on its way.
        Http::swap(new Factory);
        Http::fake(['*/issue-token' => Http::response(['access_token' => 't', 'expires_in' => 3600]), '*/cancel' => function () use ($second) {
            app(KeepAnswer::class)->said($second->id, new Said('In_Transit', Phase::Moving), now());

            return Http::response(['code' => 200]);
        }]);
        $this->assertParcelRefused('moving', fn () => app(CancelParcel::class)($second));
        $this->assertSame(['booked', OrderState::Sent], [$second->refresh()->state, $second->order->refresh()->state]);

        $moving = $this->booked();
        $moving->update(['phase' => Phase::Moving]);
        $this->assertParcelRefused('moving', fn () => app(CancelParcel::class)($moving, calledThem: true));
    }

    public function test_pathao_asks_for_a_new_pass_once(): void
    {
        [$first, $second] = [$this->start(null, $this->account(CourierName::Pathao)), $this->start(null, $this->account(CourierName::Pathao))];
        $taken = fn (string $id) => Http::response(['code' => 200, 'data' => ['consignment_id' => $id, 'order_status' => 'Pending']]);
        $pass = new \ArrayObject(['is old' => false]);
        Http::fake([
            '*/issue-token' => Http::sequence()->push(['access_token' => 'old', 'expires_in' => 3600])->push(['access_token' => 'new', 'expires_in' => 3600]),
            '*/orders' => fn (Request $request) => $pass['is old'] && $request->hasHeader('Authorization', 'Bearer old')
                ? Http::response([], 401) : $taken($pass['is old'] ? 'DL2' : 'DL1'),
        ]);

        $this->assertSame('booked', $this->send($first)->state);
        $pass['is old'] = true;
        $this->assertSame(['booked', 'DL2'], [$this->send($second)->state, $second->code]);
        Http::assertSentCount(5);
    }

    public function test_redx_wants_an_area(): void
    {
        $account = $this->account(CourierName::Redx);
        $order = $this->order();
        $this->assertSame('refused,area', $this->send($this->start($order, $account))->reason);

        $parcel = app(StartParcel::class)($order->id, $order->refresh()->version, $account, 750, null, ['id' => '12', 'name' => 'Mirpur DOHS']);
        Http::fake(['https://openapi.redx.com.bd/v1.0.0-beta/parcel' => Http::response(['tracking_id' => '21A427TU4BN3R'])]);
        $this->assertSame(['booked', '21A427TU4BN3R'], [$this->send($parcel)->state, $parcel->code]);
        Http::assertSent(fn (Request $request) => $request->hasHeader('API-ACCESS-TOKEN', 'Bearer jwt-7788') && $request['delivery_area_id'] === 12 && $request['parcel_weight'] === 750 && $request['cash_collection_amount'] === '1070');
    }

    public function test_a_code_typed_by_hand_needs_no_account_and_ends_with_its_order(): void
    {
        $order = $this->order();
        $parcel = app(StartParcel::class)->byHand($order->id, $order->version, 'Sundarban', 'SB-77');
        $this->assertSame(['booked', 'Sundarban', null], [$parcel->state, $parcel->courierLabel(), $parcel->next_ask_at]);

        app(MoveOrder::class)($order->id, OrderState::Cancelled, $order->version);
        $this->assertSame('cancelled', $parcel->refresh()->state);
    }

    public function test_keys_are_kept_only_after_the_courier_took_them_and_never_in_the_clear(): void
    {
        Http::fake(['*/get_balance' => Http::sequence()->push([], 401)->push(['status' => 200, 'current_balance' => 0])]);
        try {
            app(SaveAccount::class)->keys(CourierName::Steadfast, self::KEYS['steadfast']);
            $this->fail('Wrong keys were kept.');
        } catch (CourierFailed $e) {
            $this->assertSame('keys', $e->why);
        }
        $this->assertSame(0, CourierAccount::query()->count());

        app(SaveAccount::class)->keys(CourierName::Steadfast, self::KEYS['steadfast']);
        $row = (array) DB::table('courier_accounts')->first();
        $account = CourierAccount::query()->firstOrFail();
        $this->assertSame(['abcd', true, self::KEYS['steadfast']], [$account->key_end, $account->usual, $account->keys]);
        $this->assertStringNotContainsString('secret-1', implode('|', $row).DB::table('audit_entries')->get()->toJson().$account->toJson());
        $this->assertStringNotContainsString($account->door, implode('|', $row));
    }

    public function test_new_keys_keep_the_address_the_courier_writes_to(): void
    {
        $account = $this->account();
        $account->update(['state' => 'refused']);
        Http::fake(['*/get_balance' => Http::response(['status' => 200])]);
        app(SaveAccount::class)->keys(CourierName::Steadfast, ['api_key' => 'other-9999', 'secret_key' => 's']);

        $this->assertSame([$account->door, 'ready', '9999'], [$account->refresh()->door, $account->state, $account->key_end]);
    }

    public function test_an_account_cannot_be_forgotten_while_a_parcel_is_out(): void
    {
        $parcel = $this->booked();
        $this->assertFalse(app(SaveAccount::class)->forget($this->accountOf($parcel)));

        app(KeepAnswer::class)->letGo($parcel->id);
        $this->assertTrue(app(SaveAccount::class)->forget($this->accountOf($parcel)));
        $this->assertSame(['refused', []], [$this->accountOf($parcel)->refresh()->state, $this->accountOf($parcel)->keys]);
    }

    public function test_a_knock_makes_us_ask_and_never_moves_an_order_itself(): void
    {
        $parcel = $this->booked();
        $this->travel(1)->minutes();
        $body = ['consignment_id' => 1424107, 'invoice' => $parcel->ref, 'status' => 'delivered', 'cod_amount' => 1070, 'updated_at' => '2026-12-30 10:00:00'];

        $this->knock($this->accountOf($parcel), $body)->assertOk()->assertExactJson(['status' => 'success'])->assertCookieMissing('poshora-session');
        $this->assertSame(OrderState::Packed, $parcel->order->refresh()->state);
        Queue::assertPushed(AskParcel::class, 1);

        // The same one a hundred times is one.
        for ($i = 0; $i < 5; $i++) {
            $this->knock($this->accountOf($parcel), $body)->assertOk();
        }
        Queue::assertPushed(AskParcel::class, 1);
        $this->assertSame(1, CourierMessage::query()->count());
        $this->assertNotNull($this->accountOf($parcel)->refresh()->heard_at);
    }

    public function test_a_drum_roll_of_different_knocks_waits_for_the_clock(): void
    {
        // The courier's last answer is old and stays old, as when it does not answer at all.
        $parcel = $this->booked();
        $this->travel(5)->minutes();
        for ($i = 0; $i < 5; $i++) {
            $this->knock($this->accountOf($parcel), ['consignment_id' => 1424107, 'status' => "s$i"])->assertOk();
        }

        Queue::assertPushed(AskParcel::class, 1);
        $this->assertTrue($parcel->refresh()->next_ask_at?->lessThan(now()->addMinute()));

        $this->travel(21)->seconds();
        $this->knock($this->accountOf($parcel), ['consignment_id' => 1424107, 'status' => 's9'])->assertOk();
        // The first question still waits in the queue, so there is no second one behind it.
        Queue::assertPushed(AskParcel::class, 1);
    }

    public function test_strangers_at_the_door(): void
    {
        $parcel = $this->booked();
        $account = $this->accountOf($parcel);
        $body = ['consignment_id' => 1424107, 'status' => 'delivered'];

        $this->knock($account, $body, 'Bearer wrong')->assertUnauthorized();
        $this->knock($account, $body, 'knock-knock')->assertUnauthorized();
        $this->postJson('/hooks/courier/'.str_repeat('a', 40), $body)->assertNotFound();
        $this->postJson('/hooks/courier/x', $body)->assertNotFound();
        $this->getJson("/hooks/courier/$account->door")->assertNotFound();
        $this->call('POST', "/hooks/courier/$account->door", server: ['HTTP_AUTHORIZATION' => 'Bearer knock-knock'], content: 'not json')->assertStatus(400);
        $this->call('POST', "/hooks/courier/$account->door", server: ['HTTP_AUTHORIZATION' => 'Bearer knock-knock'], content: (string) json_encode(['x' => str_repeat('a', 70000)]))->assertStatus(413);
        app(Tenant::class)->enter($this->shop);
        $this->assertSame(0, CourierMessage::query()->count());
        Queue::assertNotPushed(AskParcel::class);
    }

    public function test_a_knock_about_another_shops_parcel_finds_nothing(): void
    {
        $theirs = $this->booked();
        $other = $this->shop($this->person('+8801712000002', 'Karim'), 'karim-store');
        $mine = app(Tenant::class)->run($other, fn () => $this->account());

        $this->knock($mine, ['consignment_id' => 1424107, 'invoice' => $theirs->ref, 'status' => 'delivered'])->assertOk();
        Queue::assertNotPushed(AskParcel::class);
    }

    public function test_pathao_sets_its_address_up_and_is_known_by_its_secret(): void
    {
        $account = $this->account(CourierName::Pathao);
        $word = 'f3992ecc-59da-4cbe-a049-a13da2018d51';
        $this->postJson("/hooks/courier/$account->door", ['event' => 'webhook_integration'], ['X-Pathao-Merchant-Webhook-Integration-Secret' => $word])
            ->assertStatus(202)->assertHeader('X-Pathao-Merchant-Webhook-Integration-Secret', $word);

        $this->postJson("/hooks/courier/$account->door", ['event' => 'order.delivered'])->assertUnauthorized();
        $this->postJson("/hooks/courier/$account->door", ['event' => 'order.delivered', 'consignment_id' => 'DL1'], ['X-Pathao-Signature' => 'knock-knock'])->assertStatus(202);
    }

    public function test_the_clock_hands_every_due_parcel_out_once_and_skips_refused_keys(): void
    {
        $parcel = $this->booked();
        DB::table('parcels')->where('id', $parcel->id)->update(['next_ask_at' => now()->subMinute()]);
        app(Tenant::class)->forget();

        $this->assertSame([$parcel->id], array_map(fn ($row) => $row->id, DB::select('select * from parcels_due(10)')));
        $this->assertSame([], DB::select('select * from parcels_due(10)'));

        app(Tenant::class)->enter($this->shop);
        DB::table('parcels')->where('id', $parcel->id)->update(['next_ask_at' => now()->subMinute()]);
        $this->accountOf($parcel)->update(['state' => 'refused']);
        $this->assertSame([], DB::select('select * from parcels_due(10)'));
    }

    /** The courier has lost sight of it, and shows another code for it than its number. */
    private function unknown(Parcel $parcel): Parcel
    {
        $parcel->update(['phase' => Phase::Unknown, 'code' => 'SFR-SAME-ORDER']);
        Http::swap(new Factory);
        Http::fake(['*/status_by_*' => Http::response([], 404)]);

        return $parcel->refresh();
    }

    private function accountOf(Parcel $parcel): CourierAccount
    {
        return $parcel->account ?? $this->fail('The parcel has no account.');
    }

    /**
     * @param  array<string, mixed>  $body
     * @return TestResponse<Response>
     */
    private function knock(CourierAccount $account, array $body, string $sign = 'Bearer knock-knock'): TestResponse
    {
        $answer = $this->postJson("/hooks/courier/$account->door", $body, ['Authorization' => $sign]);
        app(Tenant::class)->enter($this->shop);

        return $answer;
    }

    private function assertRefused(string $reason, callable $work): void
    {
        $this->assertParcelRefused($reason, $work);
    }

    private function assertParcelRefused(string $reason, callable $work): void
    {
        try {
            $work();
            $this->fail("Not refused, wanted $reason.");
        } catch (ParcelRefused $e) {
            $this->assertSame($reason, $e->reason);
        }
    }

    private function assertDatabaseSays(string $code, \Closure $work): void
    {
        try {
            DB::transaction(fn () => $work());
            $this->fail("The database allowed it, wanted $code.");
        } catch (QueryException $e) {
            $this->assertSame($code, (string) $e->getCode());
        }
    }

    public function test_the_second_number_goes_along_to_every_courier(): void
    {
        $order = fn () => app(WriteOrder::class)->take(new StaffOrder(new Buyer('Labonee', '+8801819336200', 'House 14, Road 3', 'dhaka', null, '+8801912345678'), Basket::of([$this->sari->id => 1]), null, 0, 107000), 'hand', (string) Str::uuid());
        foreach ([[CourierName::Steadfast, 'alternative_phone'], [CourierName::Pathao, 'recipient_secondary_phone'], [CourierName::Redx, 'instruction']] as [$courier, $field]) {
            Http::swap(new Factory);
            Http::preventStrayRequests();
            Http::fake(['*token*' => Http::response(['access_token' => 'jwt', 'expires_in' => 3600]), '*' => Http::response([], 500)]);
            $new = $order();
            $new = app(MoveOrder::class)($new->id, OrderState::Confirmed, $new->version, true);
            $this->send(app(StartParcel::class)($new->id, $new->version, $this->account($courier), area: ['id' => '1', 'name' => 'Dhanmondi']));
            $sent = Http::recorded(fn (Request $request) => str_contains((string) ($request->data()[$field] ?? ''), '01912345678'));
            $this->assertCount(1, $sent, $courier->value.' '.json_encode(Http::recorded()->map(fn (array $pair) => [$pair[0]->url(), $pair[0]->data()])));
        }
    }

    public function test_the_weight_is_added_up_from_what_the_sizes_weigh(): void
    {
        $order = $this->order();
        $page = function () use ($order): array {
            $row = $this->actingAs($this->owner)->get('/s/rongdhonu/couriers')->assertOk()->inertiaProps('orders.0');
            $box = $this->get("/s/rongdhonu/orders/$order->id")->assertOk()->inertiaProps('courier');
            app(Tenant::class)->enter($this->shop);
            $this->assertSame([$row['weight'], $row['no_weight']], [$box['weight'], $box['no_weight']]);

            return [$row['weight'], $row['no_weight']];
        };
        $this->account();
        // Nobody wrote any weight, so nothing is missed.
        $this->assertSame([500, []], $page());
        $this->sari->update(['grams' => 750]);
        $this->assertSame([750, []], $page());

        $mug = Variant::query()->create(['product_id' => Product::query()->create(['name' => 'Mug', 'status' => 'live'])->id, 'price' => 30000]);
        app(StockBook::class)->move($mug->id, Kind::Opening, 5);
        $two = app(WriteOrder::class)->take(new StaffOrder(new Buyer('Labonee', '+8801819336200', 'House 14, Road 3', 'dhaka'), Basket::of([$this->sari->id => 2, $mug->id => 1]), null, 0, 237000), 'hand', (string) Str::uuid());
        $this->assertSame(['grams' => 500, 'over' => null, 'missing' => ['Mug']], Weight::of([$two->id])[$two->id]);
        $mug->update(['grams' => 300]);
        $this->assertSame(['grams' => 1800, 'over' => null, 'missing' => []], Weight::of([$two->id])[$two->id]);
        // More than a courier takes stays inside what the form allows.
        $mug->update(['grams' => 30000]);
        $this->assertSame(30000, Weight::of([$two->id])[$two->id]['grams']);
    }

    public function test_a_refused_second_number_is_named(): void
    {
        foreach ([[CourierName::Steadfast, 'alternative_phone', 'phone2'], [CourierName::Pathao, 'recipient_secondary_phone', 'phone2'], [CourierName::Redx, 'instruction', 'note_phone2']] as [$courier, $field, $says]) {
            Http::swap(new Factory);
            Http::preventStrayRequests();
            Http::fake(['*token*' => Http::response(['access_token' => 'jwt', 'expires_in' => 3600]), '*' => Http::response(['errors' => [$field => ['is wrong']], 'validation_errors' => [$field => ['is wrong']]], 422)]);
            $new = app(WriteOrder::class)->take(new StaffOrder(new Buyer('Labonee', '+8801819336200', 'House 14, Road 3', 'dhaka', null, '+8801912345678'), Basket::of([$this->sari->id => 1]), null, 0, 107000), 'hand', (string) Str::uuid());
            $new = app(MoveOrder::class)($new->id, OrderState::Confirmed, $new->version, true);
            $this->send(app(StartParcel::class)($new->id, $new->version, $this->account($courier), area: ['id' => '1', 'name' => 'Dhanmondi']));
            $this->assertStringContainsString((string) __("couriers.fields.$says"), (string) ParcelView::why(Parcel::query()->where('order_id', $new->id)->latest('id')->firstOrFail()), $courier->value);
        }
    }

    public function test_goods_heavier_than_a_parcel_are_said_and_an_earlier_try_keeps_its_own_weight(): void
    {
        $order = app(WriteOrder::class)->take(new StaffOrder(new Buyer('Labonee', '+8801819336200', 'House 14, Road 3', 'dhaka'), Basket::of([$this->sari->id => 8]), null, 0, 807000), 'hand', (string) Str::uuid());
        $order = app(MoveOrder::class)($order->id, OrderState::Confirmed, $order->version, true);
        $this->account();
        $this->sari->update(['grams' => 5000]);
        $this->assertSame(['grams' => 30000, 'over' => 40000, 'missing' => []], Weight::of([$order->id])[$order->id]);
        $box = $this->actingAs($this->owner)->get("/s/rongdhonu/orders/$order->id")->assertOk()->inertiaProps('courier');
        $this->assertSame([30000, 40000], [$box['weight'], $box['heavy']]);
    }
}
