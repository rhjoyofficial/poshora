<?php

namespace Tests\Feature;

use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Shop;
use App\Modules\Woo\Actions\JoinWoo;
use App\Modules\Woo\Jobs\CheckWoo;
use App\Modules\Woo\Models\WooShop;
use App\Support\StrangerSite;
use Closure;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as Sent;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Page;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\PlanCase;

/** A seller joins the own WooCommerce shop without typing a key. */
final class WooJoinTest extends PlanCase
{
    private const HOME = '/s/rongdhonu/woo';

    private const KEY = 'ck_0123456789abcdef0123456789abcdef01234567';

    private const SECRET = 'cs_0123456789abcdef0123456789abcdef01234567';

    /** @var list<array<string, mixed>> what their shop has as webhooks */
    private array $hooks = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->bind(StrangerSite::class, fn () => new StrangerSite(fn (string $host) => str_contains($host, 'inside') ? ['10.0.0.5'] : ['93.184.215.14'], 0));
        Http::preventStrayRequests();
        $this->actingAs($this->owner);
    }

    /** @return array<string, array{string, string|null}> */
    public static function addresses(): array
    {
        return [
            'plain' => ['old.example', 'https://old.example'], 'not secret' => ['http://old.example/', 'https://old.example'],
            'in a folder' => ['https://old.example/shop/', 'https://old.example/shop'], 'from the browser' => ['https://old.example/wp-admin/edit.php?post_type=shop_order', 'https://old.example'],
            'a number' => ['http://127.0.0.1', null], 'a port' => ['https://old.example:8080', null], 'with a name in it' => ['https://a:b@old.example', null], 'words' => ['my shop', null],
        ];
    }

    #[DataProvider('addresses')]
    public function test_what_is_an_address(string $typed, ?string $address): void
    {
        $this->assertSame($address, JoinWoo::address($typed));
    }

    public function test_the_seller_says_yes_over_there_and_the_keys_come_once(): void
    {
        [$to, $word, $back] = $this->asked();
        $this->assertStringStartsWith('https://old.example/wc-auth/v1/authorize?', $to);
        parse_str((string) parse_url($to, PHP_URL_QUERY), $with);
        $this->assertSame(['read_write', (string) $this->shop->id], [$with['scope'], $with['user_id']]);

        $this->bring(str_repeat('0', 64))->assertNotFound();
        $this->bring($word, ['key_permissions' => 'read'])->assertStatus(400);
        $this->bring($word, ['consumer_key' => "ck_x\n"])->assertStatus(400);
        $this->bring($word)->assertOk();
        $this->bring($word)->assertNotFound();
        // Nothing is asked with the keys until the owner is back.
        $this->assertSame('came', $this->woo()->state);
        Queue::assertNotPushed(CheckWoo::class);
        $this->get("$back?success=1&user_id=1")->assertRedirect(self::HOME);
        $this->get($back)->assertRedirect(self::HOME);
        Queue::assertPushed(CheckWoo::class, 1);

        $woo = $this->woo();
        $this->assertSame(['checks', self::KEY], [$woo->state, $woo->keys['key'] ?? null]);
        $raw = json_encode(DB::table('woo_shops')->first());
        $this->assertStringNotContainsString(self::SECRET, (string) $raw);
        $this->assertStringNotContainsString($woo->door_secret, (string) $raw);
        $this->assertStringNotContainsString($word, (string) $raw);
    }

    public function test_a_word_ends_and_a_new_one_puts_the_old_one_out(): void
    {
        [, $old] = $this->asked();
        [, $new] = $this->asked();
        $this->bring($old)->assertNotFound();
        $this->in(fn () => WooShop::query()->update(['word_until' => DB::raw("now() - interval '1 second'")]));
        $this->bring($new)->assertNotFound();
    }

    public function test_with_good_keys_it_is_joined_and_their_shop_tells_us_of_orders(): void
    {
        $woo = $this->joined();
        $this->assertSame(['on', null], [$woo->state, $woo->fault]);
        $this->assertSame(['order.created', 'order.updated'], array_column($this->hooks, 'topic'));
        $this->assertSame([$woo->doorAddress()], array_values(array_unique(array_column($this->hooks, 'delivery_url'))));
        Http::assertSent(fn (Sent $sent) => $sent->hasHeader('Authorization', 'Basic '.base64_encode(self::KEY.':'.self::SECRET)));

        // Once more, after their shop switched one off: none is made twice.
        $this->hooks[0]['status'] = 'disabled';
        $this->in(fn () => $woo->update(['state' => 'checks']));
        $this->check($woo);
        $this->assertSame(['active', 'active'], array_column($this->hooks, 'status'));

        $this->post(self::HOME, ['address' => 'other.example'])->assertSessionHasErrors('address');
        $this->delete(self::HOME)->assertRedirect();
        $this->assertSame([[], 0], [$this->hooks, $this->in(fn () => WooShop::query()->count())]);
    }

    public function test_why_it_was_not_joined(): void
    {
        foreach ([[401, 'refused'], [404, 'gone'], [500, 'silent'], [302, 'gone']] as [$status, $why]) {
            [, $word, $back] = $this->asked();
            $this->bring($word)->assertOk();
            $this->get($back)->assertRedirect();
            Http::swap(new Factory);
            Http::fake(['*' => Http::response('{}', $status, ['Location' => 'https://elsewhere.example/'])]);
            $this->check($this->woo());
            $this->assertSame(['stopped', $why], [$this->woo()->state, $this->woo()->fault]);
            Http::assertSentCount(1);
        }
        // Leaving works also when their site is dead.
        $this->delete(self::HOME)->assertRedirect();
        $this->assertSame(0, $this->in(fn () => WooShop::query()->count()));
    }

    public function test_when_somebody_else_said_yes_the_keys_are_thrown_away(): void
    {
        $other = $this->person('+8801711111113');
        foreach ([null, $other] as $who) {
            $this->actingAs($this->owner);
            [, $word, $back] = $this->asked();
            $this->bring($word)->assertOk();
            $who === null ? Auth::logout() : $this->actingAs($who);
            $this->get($back)->assertOk()->assertInertia(fn (Page $page) => $page->component('problem')->where('status', 'stranger'));
            $this->assertSame(0, $this->in(fn () => WooShop::query()->count()));
            $this->get($back)->assertNotFound();
        }
        Queue::assertNotPushed(CheckWoo::class);

        // The one who sent it was quicker and came back first. The real owner comes a moment later: it ends, over there too.
        $this->actingAs($this->owner);
        $back = null;
        $this->joined($back);
        $this->assertCount(2, $this->hooks);
        $this->actingAs($other)->get((string) $back)->assertOk();
        $this->assertSame([[], 0], [$this->hooks, $this->in(fn () => WooShop::query()->count())]);
        // Twice above and once here.
        $this->assertSame(3, $this->in(fn () => DB::table('audit_entries')->where('action', 'woo.stranger')->count()));
    }

    public function test_keys_that_nobody_comes_back_for_are_forgotten(): void
    {
        [, $word, $back] = $this->asked();
        $this->bring($word)->assertOk();
        DB::select('select forget_woo_asks()');
        $this->assertSame('came', $this->woo()->state);
        $this->in(fn () => WooShop::query()->update(['back_until' => DB::raw("now() - interval '1 second'")]));
        $this->get($back)->assertNotFound();
        DB::select('select forget_woo_asks()');
        $this->assertSame(0, $this->in(fn () => WooShop::query()->count()));
    }

    public function test_an_address_inside_our_own_network_is_never_asked(): void
    {
        [, $word, $back] = $this->asked('inside.example');
        $this->bring($word)->assertOk();
        $this->get($back)->assertRedirect();
        Http::fake();
        $this->check($this->woo());
        Http::assertNothingSent();
        $this->assertSame('gone', $this->woo()->fault);
    }

    public function test_the_door_hears_only_what_is_signed(): void
    {
        $woo = $this->joined();
        $at = parse_url($woo->doorAddress(), PHP_URL_PATH);
        $knock = fn (string $text, string $with): TestResponse => $this->call('POST', (string) $at, server: ['HTTP_X-WC-Webhook-Signature' => base64_encode(hash_hmac('sha256', $text, $with, true)), 'CONTENT_TYPE' => 'application/json'], content: $text);
        $knock('{"id":1}', 'wrong')->assertStatus(401);
        $this->assertNull($this->woo()->heard_at);
        $knock('webhook_id=7', $woo->door_secret)->assertOk();
        $this->assertNotNull($this->woo()->heard_at);
        $this->post('/hooks/woo/'.str_repeat('a', 40))->assertNotFound();
    }

    public function test_only_the_owner_and_not_when_it_is_switched_off(): void
    {
        $manager = $this->person('+8801711111112');
        $this->seat($this->shop, $manager, Role::Manager);
        $this->actingAs($manager)->post(self::HOME, ['address' => 'old.example'])->assertForbidden();
        $this->delete(self::HOME)->assertForbidden();
        config(['poshora.woo' => 'off']);
        $this->actingAs($this->owner)->post(self::HOME, ['address' => 'old.example'])->assertNotFound();
    }

    /** @return array{string, string, string} where the seller is sent, the word for the keys, and the address to come back to */
    private function asked(string $address = 'old.example'): array
    {
        $to = (string) $this->post(self::HOME, ['address' => $address])->assertSessionHasNoErrors()->assertRedirect()->headers->get('Location');
        parse_str((string) parse_url($to, PHP_URL_QUERY), $with);
        $door = is_string($with['callback_url'] ?? null) ? $with['callback_url'] : '';

        return [$to, substr($door, -64), (string) parse_url(is_string($with['return_url'] ?? null) ? $with['return_url'] : '', PHP_URL_PATH)];
    }

    /**
     * @param  array<string, mixed>  $more
     * @return TestResponse<Response>
     */
    private function bring(string $word, array $more = []): TestResponse
    {
        return $this->postJson("/hooks/woo/keys/$word", $more + ['key_id' => 1, 'user_id' => '1', 'consumer_key' => self::KEY, 'consumer_secret' => self::SECRET, 'key_permissions' => 'read_write']);
    }

    /** @param-out string $back */
    private function joined(?string &$back = null): WooShop
    {
        [, $word, $back] = $this->asked();
        $this->bring($word)->assertOk();
        $this->get($back)->assertRedirect();
        Http::fake(function (Sent $sent) {
            $path = (string) parse_url($sent->url(), PHP_URL_PATH);
            $id = (int) basename($path);
            if (str_ends_with($path, '/webhooks') && $sent->method() === 'POST') {
                $this->hooks[] = ['id' => count($this->hooks) + 1] + $sent->data();
            } elseif ($sent->method() === 'PUT') {
                $this->hooks = array_map(fn (array $hook) => $hook['id'] === $id ? $sent->data() + $hook : $hook, $this->hooks);
            } elseif ($sent->method() === 'DELETE') {
                $this->hooks = array_values(array_filter($this->hooks, fn (array $hook) => $hook['id'] !== $id));
            }

            return Http::response(str_contains($path, '/webhooks') ? $this->hooks : [['id' => 1]]);
        });
        $this->check($this->woo());

        return $this->woo();
    }

    private function check(WooShop $woo): void
    {
        app()->call([new CheckWoo($woo->shop_id, $woo->id), 'handle']);
    }

    private function woo(): WooShop
    {
        return $this->in(fn () => WooShop::query()->sole());
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    private function in(Closure $work): mixed
    {
        $this->enter();

        return $work();
    }
}
