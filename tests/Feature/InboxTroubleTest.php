<?php

namespace Tests\Feature;

use App\Modules\Accounts\Models\User;
use App\Modules\Ads\Models\Campaign;
use App\Modules\Ads\Models\SpendAccount;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\Variant;
use App\Modules\Inbox\Actions\SendReply;
use App\Modules\Inbox\Contracts\Mailbox;
use App\Modules\Inbox\InboxFailed;
use App\Modules\Inbox\Jobs\FetchPicture;
use App\Modules\Inbox\Jobs\SendMessage;
use App\Modules\Inbox\Models\Chat;
use App\Modules\Inbox\Models\ChatMessage;
use App\Modules\Inbox\Models\InboxLine;
use App\Modules\Inbox\Outside\MetaMailbox;
use App\Modules\Orders\FromChat;
use App\Modules\Orders\Models\Order;
use App\Modules\Shops\Models\Shop;
use App\Modules\Stock\Enums\Kind;
use App\Modules\Stock\StockBook;
use App\Support\StrangerSite;
use App\Support\Tenancy\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/** What goes wrong between Meta, the queue and two people who read at once. */
final class InboxTroubleTest extends TestCase
{
    private const PAGE = '111000111';

    private const PHONE = '222000222';

    private const BUYER = '9988776655';

    private const SIGN = 'BD.13491208655302741918';

    private Shop $shop;

    protected function setUp(): void
    {
        parent::setUp();
        config(['poshora.inbox.secret' => 'app-secret', 'poshora.inbox.address' => 'https://graph.test/v27.0', 'poshora.ads.meta' => 'https://graph.test/v27.0']);
        Storage::fake('private_photos');
        $owner = $this->person();
        $this->shop = $this->shop($owner);
        $this->enter();
        InboxLine::query()->create(['place' => 'messenger', 'outside_id' => self::PAGE, 'name' => 'Rongdhonu', 'secret' => 'page-key']);
        InboxLine::query()->create(['place' => 'whatsapp', 'outside_id' => self::PHONE, 'name' => '01712000001', 'secret' => 'phone-key']);
        $this->actingAs($owner);
    }

    private function enter(?Shop $shop = null): void
    {
        app(Tenant::class)->enter($shop ?? $this->shop);
    }

    /**
     * @param  array<mixed>  $post
     * @return TestResponse<Response>
     */
    private function hear(array $post): TestResponse
    {
        $text = (string) json_encode($post);
        app(Tenant::class)->forget();
        $answer = $this->call('POST', '/hooks/meta', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $text, 'app-secret')], $text);
        $this->enter();

        return $answer;
    }

    /**
     * @param  array<mixed>  $event
     * @return TestResponse<Response>
     */
    private function messenger(array $event, bool $fromUs = false, ?int $at = null): TestResponse
    {
        [$buyer, $us] = [['id' => self::BUYER], ['id' => self::PAGE]];

        return $this->hear(['object' => 'page', 'entry' => [['id' => self::PAGE, 'messaging' => [
            ['sender' => $fromUs ? $us : $buyer, 'recipient' => $fromUs ? $buyer : $us, 'timestamp' => $at ?? now()->getTimestampMs(), ...$event],
        ]]]]);
    }

    /**
     * @param  array<mixed>  $value
     * @return TestResponse<Response>
     */
    private function whatsapp(array $value, string $field = 'messages'): TestResponse
    {
        return $this->hear(['object' => 'whatsapp_business_account', 'entry' => [['id' => '1', 'changes' => [
            ['field' => $field, 'value' => ['metadata' => ['phone_number_id' => self::PHONE], ...$value]],
        ]]]]);
    }

    /**
     * @param  array<mixed>  $more
     * @return TestResponse<Response>
     */
    private function fromWhatsapp(string $id, ?string $phone, ?string $sign, array $more = ['type' => 'text', 'text' => ['body' => 'hi']], ?int $at = null): TestResponse
    {
        return $this->whatsapp([
            'contacts' => [array_filter(['profile' => ['name' => 'Labonee'], 'wa_id' => $phone, 'user_id' => $sign])],
            'messages' => [array_filter(['from' => $phone, 'from_user_id' => $sign, 'id' => $id, 'timestamp' => (string) ($at ?? now()->timestamp)]) + $more],
        ]);
    }

    private function reply(Chat $chat, string $text = 'ok', ?string $key = null): ChatMessage
    {
        $message = app(SendReply::class)($chat->id, $text, $key ?? (string) Str::uuid(), 'Sabrina');
        $this->enter();

        return $message->refresh();
    }

    /** @return array<string, mixed> */
    private function props(string $path): array
    {
        $props = [];
        $this->get("/s/rongdhonu$path")->assertOk()->assertInertia(function ($page) use (&$props): void {
            $props = $page->toArray()['props'];
        });
        $this->enter();

        return $props;
    }

    public function test_a_buyer_who_blocked_the_page_does_not_stop_the_page(): void
    {
        $this->app->bind(Mailbox::class, MetaMailbox::class);
        Http::fake(['*/messages' => Http::response(['error' => ['code' => 200, 'error_subcode' => 1545041]], 400), '*' => Http::response([], 404)]);
        $this->messenger(['message' => ['mid' => 'm1', 'text' => 'hi']]);
        $one = $this->reply(Chat::query()->sole());
        $line = InboxLine::query()->where('place', 'messenger')->sole();
        $this->assertSame(['gone', 'ok'], [$one->fault, $line->state]);
    }

    public function test_a_closed_shop_keeps_nothing_new(): void
    {
        $this->fromWhatsapp('wamid.before', '8801819336200', 'BD.1')->assertOk();
        $this->assertSame(1, ChatMessage::query()->count());
        $this->shop->refresh()->update(['status' => 'closed']);
        // Meta hears "ok", so it does not send the same again for days.
        $this->fromWhatsapp('wamid.after', '8801819336200', 'BD.1')->assertOk();
        $this->assertSame(1, ChatMessage::query()->count());
    }

    public function test_all_pictures_of_a_message_are_kept_or_named(): void
    {
        Queue::fake();
        $photo = fn (string $n) => ['type' => 'image', 'payload' => ['url' => "https://scontent.test/$n.jpg"]];
        $this->messenger(['message' => ['mid' => 'm1', 'attachments' => [$photo('a'), $photo('b'), $photo('c')]]]);
        Queue::assertPushed(FetchPicture::class, 3);
        $this->assertSame([3, 3], [ChatMessage::query()->count(), Chat::query()->sole()->unread]);
    }

    public function test_a_number_abroad_is_shown_as_it_is(): void
    {
        $this->fromWhatsapp('w1', '971501234567', 'AE.1');
        $chat = Chat::query()->sole();
        $about = $this->props("/inbox/$chat->id")['chat'];
        $this->assertContains($about['phone'], ['+971501234567', '971501234567', '00971501234567']);
    }

    public function test_a_new_ad_without_a_known_campaign_does_not_keep_the_old_one(): void
    {
        SpendAccount::query()->create(['place' => 'meta', 'code' => '12345', 'secret' => 'ads-key', 'key_end' => 'skey', 'rate' => '125']);
        $this->app->bind(Mailbox::class, MetaMailbox::class);
        config(['poshora.ads.driver' => 'real']);
        Http::fake(['graph.test/v27.0/120210000000055*' => Http::response(['account_id' => '12345', 'campaign' => ['id' => '120210000000001', 'name' => 'Eid']]),
            'graph.test/v27.0/120210000000066*' => Http::response([], 503), '*' => Http::response(['first_name' => 'N'])]);
        $this->messenger(['message' => ['mid' => 'm1', 'text' => 'hi', 'referral' => ['ad_id' => '120210000000055']]]);
        $this->messenger(['message' => ['mid' => 'm2', 'text' => 'hi', 'referral' => ['ad_id' => '120210000000066']]]);
        $chat = Chat::query()->sole();
        $this->assertSame('120210000000066', $chat->ad_id);
        $this->assertNull($chat->campaign_id, 'ad 66 stands beside campaign '.Campaign::query()->find($chat->campaign_id)?->name);
    }

    public function test_a_cleared_chat_stays_gone_when_the_same_post_comes_again(): void
    {
        $post = ['message' => ['mid' => 'm1', 'text' => 'my address is ...']];
        $at = now()->subHour()->getTimestampMs();
        $this->messenger($post, at: $at);
        $chat = Chat::query()->sole();
        $this->delete("/s/rongdhonu/inbox/$chat->id");
        $this->enter();
        $this->assertSame(0, Chat::query()->count());
        $this->messenger($post, at: $at);
        $this->assertSame(0, Chat::query()->count(), 'the chat is back with: '.ChatMessage::query()->first()?->body);
    }

    public function test_an_automatic_greeting_does_not_mark_a_message_as_read(): void
    {
        $this->messenger(['message' => ['mid' => 'm1', 'text' => 'dam koto?']]);
        $this->messenger(['message' => ['mid' => 'auto', 'text' => 'Thanks for writing. We answer soon.', 'is_echo' => true, 'app_id' => 1]], true);
        $this->assertSame(1, Chat::query()->sole()->unread);
    }

    public function test_a_long_last_message_is_given_to_the_reader(): void
    {
        $this->fromWhatsapp('w0', '8801819336200', self::SIGN, ['type' => 'text', 'text' => ['body' => 'Labonee 01819336200']]);
        $this->fromWhatsapp('w1', '8801819336200', self::SIGN, ['type' => 'text', 'text' => ['body' => 'address '.str_repeat('x ', 1100)]]);
        $this->assertNotSame('', FromChat::words(Chat::query()->sole()));
    }

    public function test_the_count_beside_the_field_makes_sense_after_consent(): void
    {
        $this->fromWhatsapp('w1', '8801819336200', self::SIGN);
        $chat = Chat::query()->sole();
        InboxLine::query()->where('place', 'whatsapp')->update(['paid_ok' => true]);
        $row = ['shop_id' => $this->shop->id, 'chat_id' => $chat->id, 'from_us' => true, 'kind' => 'text', 'body' => 'x', 'state' => 'sent'];
        ChatMessage::query()->insert(array_map(fn () => [...$row, 'once_key' => (string) Str::uuid(), 'created_at' => now()], range(1, 1200)));
        $about = $this->props("/inbox/$chat->id")['chat'];
        $this->assertLessThanOrEqual($about['free'], $about['sent'], __('ui.inbox.used', ['count' => $about['sent'], 'free' => $about['free']], 'en'));
    }

    public function test_an_answer_that_was_called_perhaps_sent_does_not_go_hours_later(): void
    {
        $this->app->bind(Mailbox::class, MetaMailbox::class);
        Http::fake(['*/messages' => Http::response(['message_id' => 'o1']), '*' => Http::response([], 404)]);
        $this->messenger(['message' => ['mid' => 'm1', 'text' => 'hi']]);
        $chat = Chat::query()->sole();
        $real = Queue::getFacadeRoot();
        Queue::fake();
        $one = $this->reply($chat);
        Queue::swap($real);
        $this->travel(5)->hours();
        $shown = $this->props("/inbox/$chat->id")['talk']['messages'][1]['state'];
        SendMessage::dispatchSync($this->shop->id, $one->id);
        $this->enter();
        $sent = Http::recorded(fn ($r) => str_ends_with($r->url(), '/messages'))->count();
        $this->assertSame(0, $sent, "the page said '$shown' and it went 5 hours later");
    }

    public function test_the_free_count_belongs_to_the_number(): void
    {
        $this->fromWhatsapp('w1', '8801819336200', self::SIGN);
        $chat = Chat::query()->sole();
        $row = ['shop_id' => $this->shop->id, 'chat_id' => $chat->id, 'from_us' => true, 'kind' => 'text', 'body' => 'x', 'state' => 'sent'];
        ChatMessage::query()->insert(array_map(fn () => [...$row, 'once_key' => (string) Str::uuid(), 'created_at' => now()], range(1, 1000)));
        InboxLine::query()->where('place', 'whatsapp')->sole()->delete();
        $second = $this->shop(User::query()->sole(), 'second');
        $this->enter($second);
        $line = InboxLine::query()->create(['place' => 'whatsapp', 'outside_id' => self::PHONE, 'name' => 'x', 'secret' => 'y']);
        $this->assertSame(1000, SendReply::sentThisMonth($line));
    }

    public function test_an_answer_of_invisible_signs_is_not_sent(): void
    {
        $this->messenger(['message' => ['mid' => 'm1', 'text' => 'hi']]);
        $chat = Chat::query()->sole();
        foreach (["\u{202E}\u{202E}", "\u{0000}", "\u{200B}\u{200D}", "\n\n"] as $n => $body) {
            $this->post("/s/rongdhonu/inbox/$chat->id", ['key' => (string) Str::uuid(), 'body' => $body]);
            $this->enter();
            $this->assertSame(0, ChatMessage::query()->where('from_us', true)->count(), "body $n was sent");
        }
    }

    public function test_a_message_that_comes_after_its_answer_is_not_new(): void
    {
        $this->messenger(['message' => ['mid' => 'e1', 'text' => 'answer', 'is_echo' => true]], true, now()->subMinute()->getTimestampMs());
        $this->messenger(['message' => ['mid' => 'm1', 'text' => 'question']], at: now()->subMinutes(2)->getTimestampMs());
        $this->assertSame(0, Chat::query()->sole()->unread);
    }

    public function test_news_of_our_own_answer_does_not_bring_a_cleared_chat_back(): void
    {
        $this->messenger(['message' => ['mid' => 'm1', 'text' => 'hi']]);
        $one = $this->reply(Chat::query()->sole());
        Chat::query()->delete();
        $this->messenger(['message' => ['mid' => 'o1', 'text' => 'ok', 'is_echo' => true, 'metadata' => $one->once_key]], true);
        $this->assertSame(0, Chat::query()->count());
    }

    public function test_news_for_another_shop_or_line_changes_nothing(): void
    {
        $this->fromWhatsapp('w1', '8801819336200', self::SIGN);
        Queue::fake();
        $one = $this->reply(Chat::query()->sole());
        ChatMessage::query()->whereKey($one->id)->update(['outside_id' => 'o1', 'state' => 'sent']);
        $other = $this->shop($this->person('+8801712000002', 'Rafi'), 'other');
        $this->enter($other);
        InboxLine::query()->create(['place' => 'whatsapp', 'outside_id' => '444000444', 'name' => 'O', 'secret' => 'x']);
        $this->enter();
        InboxLine::query()->create(['place' => 'whatsapp', 'outside_id' => '555000444', 'name' => 'O2', 'secret' => 'x']);
        foreach (['444000444', '555000444'] as $line) {
            $this->hear(['object' => 'whatsapp_business_account', 'entry' => [['changes' => [['field' => 'messages', 'value' => ['metadata' => ['phone_number_id' => $line], 'statuses' => [['id' => 'o1', 'status' => 'failed', 'biz_opaque_callback_data' => $one->once_key]]]]]]]]);
            $this->assertSame('sent', $one->refresh()->state);
        }
        $say = fn (string $s, array $m = []) => $this->whatsapp(['statuses' => [['id' => 'o1', 'status' => $s, ...$m]]]);
        $say('read');
        $say('delivered');
        $say('sent');
        $say('failed');
        $this->assertSame('read', $one->refresh()->state);
    }

    public function test_late_news_does_not_take_back_that_an_answer_cost_money(): void
    {
        $this->fromWhatsapp('w1', '8801819336200', self::SIGN);
        Queue::fake();
        $one = $this->reply(Chat::query()->sole());
        $say = fn (string $s, array $m = []) => $this->whatsapp(['statuses' => [['id' => 'o1', 'status' => $s, 'biz_opaque_callback_data' => $one->once_key, ...$m]]]);
        $say('delivered', ['pricing' => ['billable' => true]]);
        $say('sent', ['pricing' => ['billable' => false]]);
        $this->assertTrue($one->refresh()->charged);
    }

    public function test_the_month_turns_at_midnight_in_dhaka(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-31 17:59:00', 'UTC'));
        $line = InboxLine::query()->where('place', 'whatsapp')->sole();
        $chat = Chat::query()->create(['line_id' => $line->id, 'person' => 'BD.9']);
        $add = fn (string $at, string $state = 'sent') => ChatMessage::query()->create(['chat_id' => $chat->id, 'once_key' => (string) Str::uuid(), 'from_us' => true, 'kind' => 'text', 'body' => 'x', 'state' => $state, 'created_at' => Carbon::parse($at, 'UTC')]);
        $add('2026-11-30 17:59:59');
        $a = $add('2026-11-30 18:00:00');
        $add('2026-12-30 01:00:00');
        $this->assertSame(2, SendReply::sentThisMonth($line));
        ChatMessage::query()->whereKey($a->id)->update(['state' => 'failed']);
        $this->assertSame(1, SendReply::sentThisMonth($line));
        ChatMessage::query()->whereKey($a->id)->update(['state' => 'failed']);
        $this->assertSame(1, SendReply::sentThisMonth($line));
        Carbon::setTestNow(Carbon::parse('2026-12-31 18:00:00', 'UTC'));
        $this->assertSame(0, SendReply::sentThisMonth($line));
        Carbon::setTestNow();
    }

    public function test_odd_messages_are_kept_and_never_stop_the_door(): void
    {
        $n = 0;
        foreach (['😀👨‍👩‍👧‍👦', "\u{202E}abc\u{0000}", str_repeat('ক', 6000), str_repeat("e\u{0301}\u{0302}", 5000), str_repeat('👨‍👩‍👧‍👦', 900), "a\u{200B}", '   ', '<script>alert(1)</script>'] as $text) {
            $start = microtime(true);
            $this->fromWhatsapp('w'.++$n, '8801819336200', self::SIGN, ['type' => 'text', 'text' => ['body' => $text]])->assertOk();
            $this->assertLessThan(5.0, microtime(true) - $start, "text $n was slow");
        }
        foreach (['unsupported', 'order', 'contacts', 'unknown_new', 'nfm', 'location', 'sticker', 'video'] as $type) {
            $this->fromWhatsapp('w'.++$n, '8801819336200', self::SIGN, ['type' => $type, $type => ['x' => ['y']]])->assertOk();
        }
        $this->fromWhatsapp('r', '8801819336200', self::SIGN, ['type' => 'reaction', 'reaction' => ['emoji' => 'x']])->assertOk();
        $this->fromWhatsapp('g', '8801819336200', self::SIGN, ['type' => 'text', 'group_id' => 'g', 'text' => ['body' => 'group']])->assertOk();
        foreach ([[], ['text' => ['a']], ['text' => null], ['attachments' => [[]]], ['attachments' => 'x'], ['text' => "\xF0"]] as $m) {
            $post = @json_encode($m) === false ? ['text' => 'x'] : $m;
            $this->messenger(['message' => ['mid' => 'mm'.++$n, ...$post]])->assertOk();
        }
        $this->messenger(['reaction' => ['mid' => 'mm', 'emoji' => 'x']])->assertOk();
        $this->assertSame(0, ChatMessage::query()->whereIn('outside_id', ['r', 'g'])->count());
        $this->assertSame(16, ChatMessage::query()->where('outside_id', 'like', 'w%')->count());
        $this->assertSame($n - 16, ChatMessage::query()->where('outside_id', 'like', 'mm%')->count());
        $chat = Chat::query()->where('person', self::SIGN)->sole();
        $this->props("/inbox/$chat->id");
    }

    public function test_an_ad_of_months_ago_does_not_get_the_order_of_today(): void
    {
        $campaign = Campaign::known('meta', '77777', 'Eid', true);
        $this->travel(-5)->months();
        $this->messenger(['message' => ['mid' => 'm1', 'text' => 'hi']]);
        Chat::query()->update(['campaign_id' => $campaign?->id]);
        $this->travelBack();
        $this->messenger(['message' => ['mid' => 'm2', 'text' => 'hi again']]);
        $chat = Chat::query()->sole();
        $size = Variant::query()->create(['product_id' => Product::query()->create(['name' => 'Red saree', 'status' => 'live'])->id, 'price' => 100000]);
        app(StockBook::class)->move($size->id, Kind::Opening, 5);
        $this->post('/s/rongdhonu/orders', ['key' => (string) Str::uuid(), 'source' => 'message', 'chat' => $chat->id, 'name' => 'Labonee', 'phone' => '01819336200', 'address' => 'House 14, Dhanmondi', 'area' => 'dhaka', 'note' => '', 'delivery' => '70', 'lowered' => '', 'total' => 107000, 'lines' => [['id' => $size->id, 'pieces' => 1]]])->assertSessionHasNoErrors();
        $this->enter();
        $this->assertNull(Order::query()->sole()->campaign_id);
    }

    public function test_an_ad_pressed_in_an_old_talk_is_noted(): void
    {
        $this->messenger(['message' => ['mid' => 'm1', 'text' => 'hi']]);
        $this->messenger(['referral' => ['source' => 'ADS', 'type' => 'OPEN_THREAD', 'ad_id' => '120210000000055']]);
        $this->assertSame('120210000000055', Chat::query()->sole()->ad_id);
    }

    public function test_two_readers_do_not_wipe_a_message_nobody_saw(): void
    {
        $this->messenger(['message' => ['mid' => 'm1', 'text' => 'one']]);
        $chat = Chat::query()->sole();
        $done = false;
        DB::listen(function ($q) use (&$done, $chat): void {
            if (! $done && str_contains($q->sql, 'from "chat_messages"')) {
                $done = true;
                DB::table('chats')->where('id', $chat->id)->update(['unread' => 0]);
                DB::table('chat_messages')->insert(['shop_id' => $chat->shop_id, 'chat_id' => $chat->id, 'outside_id' => 'm2', 'from_us' => false, 'kind' => 'text', 'body' => 'two', 'state' => 'here']);
            }
        });
        $shown = array_column($this->props("/inbox/$chat->id")['talk']['messages'], 'body');
        $this->assertSame([['one'], 1], [$shown, $chat->refresh()->unread]);
    }

    public function test_the_same_key_with_other_words_is_said_and_never_swallowed(): void
    {
        $this->messenger(['message' => ['mid' => 'm1', 'text' => 'hi']]);
        $at = '/s/rongdhonu/inbox/'.Chat::query()->sole()->id;
        $key = (string) Str::uuid();
        foreach ([1, 2] as $again) {
            $this->post($at, ['key' => $key, 'body' => '950 taka'])->assertSessionHasNoErrors()->assertRedirect();
        }
        $this->post($at, ['key' => $key, 'body' => '590 taka, sorry'])->assertSessionHasErrors('body');
        $this->enter();
        $this->assertSame(['950 taka'], ChatMessage::query()->where('from_us', true)->pluck('body')->all());
    }

    public function test_a_busy_picture_server_is_asked_again(): void
    {
        $this->app->bind(Mailbox::class, MetaMailbox::class);
        $this->app->bind(StrangerSite::class, fn () => new StrangerSite(fn () => ['157.240.1.1'], 0));
        Http::fake(['scontent.test/*' => Http::response('', 503)]);
        Queue::fake();
        $this->messenger(['message' => ['mid' => 'm1', 'attachments' => [['type' => 'image', 'payload' => ['url' => 'https://scontent.test/a.jpg']]]]]);
        $one = ChatMessage::query()->sole();
        try {
            app()->call([new FetchPicture($this->shop->id, $one->id), 'handle']);
            $this->fail('It gave up.');
        } catch (InboxFailed $e) {
            $this->assertSame('away', $e->why);
        }
        $this->enter();
        $this->assertNotNull($one->refresh()->photo_from);
    }

    public function test_an_order_is_kept_when_its_chat_goes_while_the_form_is_open(): void
    {
        $this->messenger(['message' => ['mid' => 'm1', 'text' => 'hi']]);
        $id = Chat::query()->sole()->id;
        $size = Variant::query()->create(['product_id' => Product::query()->create(['name' => 'Red saree', 'status' => 'live'])->id, 'price' => 100000]);
        app(StockBook::class)->move($size->id, Kind::Opening, 5);
        Chat::query()->delete();
        $this->post('/s/rongdhonu/orders', ['key' => (string) Str::uuid(), 'source' => 'message', 'chat' => $id, 'name' => 'Labonee', 'phone' => '01819336200', 'address' => 'House 14, Dhanmondi', 'area' => 'dhaka', 'note' => '', 'delivery' => '70', 'lowered' => '', 'total' => 107000, 'lines' => [['id' => $size->id, 'pieces' => 1]]])
            ->assertSessionHasNoErrors()->assertRedirectContains('/orders/');
        $this->enter();
        $this->assertNull(Order::query()->sole()->chat_id);
    }

    public function test_a_buyer_changes_a_message_and_takes_it_back(): void
    {
        $say = fn (string $id, array $more) => $this->fromWhatsapp($id, '8801819336200', self::SIGN, $more)->assertOk();
        $say('w1', ['type' => 'text', 'text' => ['body' => '2 pieces']]);
        $chat = Chat::query()->sole();
        $this->props("/inbox/$chat->id");
        $edit = ['type' => 'edit', 'edit' => ['original_message_id' => 'w1', 'message' => ['type' => 'text', 'text' => ['body' => '3 pieces']]]];
        $say('w2', $edit);
        $say('w2', $edit);
        $shown = $this->props("/inbox/$chat->id");
        $this->assertSame([['3 pieces'], [true]], [array_column($shown['talk']['messages'], 'body'), array_column($shown['talk']['messages'], 'edited')]);
        $this->assertSame(['3 pieces', 0], [$chat->refresh()->last_text, $chat->unread]);

        $say('w3', ['type' => 'revoke', 'revoke' => ['original_message_id' => 'w1']]);
        $say('w4', $edit);
        $one = ChatMessage::query()->sole();
        $this->assertSame(['gone', null, 'gone', null, 0], [$one->kind, $one->body, $chat->refresh()->last_kind, $chat->last_text, $chat->unread]);
        $this->props('/inbox');

        // Messenger says the same in its own way. What the shop wrote is not touched by it.
        $this->messenger(['message' => ['mid' => 'm1', 'text' => 'red']]);
        $this->messenger(['message' => ['mid' => 'us', 'text' => 'ours', 'is_echo' => true]], true);
        $this->messenger(['message_edit' => ['mid' => 'm1', 'text' => 'blue', 'num_edit' => 1]]);
        $this->messenger(['message_edit' => ['mid' => 'us', 'text' => 'not ours', 'num_edit' => 1]]);
        $this->assertSame(['blue', 'ours'], ChatMessage::query()->whereIn('outside_id', ['m1', 'us'])->orderBy('id')->pluck('body')->all());
        $this->messenger(['message' => ['mid' => 'm1', 'is_deleted' => true]]);
        $this->assertSame('gone', ChatMessage::query()->where('outside_id', 'm1')->sole()->kind);
    }

    public function test_only_the_one_who_wrote_a_message_can_change_it(): void
    {
        $this->fromWhatsapp('w1', '8801819336200', self::SIGN);
        $edit = ['type' => 'revoke', 'revoke' => ['original_message_id' => 'w1']];
        // Another buyer of the same number.
        $this->fromWhatsapp('w2', '8801819336299', 'BD.OTHER', $edit)->assertOk();
        // The same buyer on the page of the shop, where the number of the message is another one's.
        $this->messenger(['message' => ['mid' => 'w1', 'is_deleted' => true]])->assertOk();
        $line = InboxLine::query()->where('place', 'whatsapp')->sole()->id;
        $this->enter($this->shop($this->person('+8801712000002', 'Rafi'), 'other'));
        DB::select('select change_chat_message(?, ?, ?, ?, ?, now())', [$line, self::SIGN, null, 'w1', 'theirs']);
        $this->enter();
        $this->assertSame(['hi', 'text'], [ChatMessage::query()->sole()->body, ChatMessage::query()->sole()->kind]);
    }

    public function test_a_change_that_overtakes_its_message_is_not_lost(): void
    {
        $photo = fn (string $n) => ['type' => 'image', 'payload' => ['url' => "https://scontent.test/$n.jpg"]];
        $this->messenger(['message' => ['mid' => 'm1', 'is_deleted' => true]]);
        $this->messenger(['message' => ['mid' => 'm1', 'text' => 'my secret', 'attachments' => [$photo('a'), $photo('b')]]]);
        $this->assertSame([['gone', 'gone'], [null, null], [null, null]], [ChatMessage::query()->pluck('kind')->all(), ChatMessage::query()->pluck('body')->all(), ChatMessage::query()->pluck('photo')->all()]);

        $edit = fn (string $words, int $at) => $this->messenger(['message_edit' => ['mid' => 'm2', 'text' => $words, 'num_edit' => 1]], at: $at);
        $now = now()->getTimestampMs();
        $edit('three', $now + 3000);
        $edit('two', $now + 2000);
        $this->messenger(['message' => ['mid' => 'm2', 'text' => 'one']], at: $now);
        $one = ChatMessage::query()->where('outside_id', 'm2')->sole();
        $this->assertSame('three', $one->body);
        // An older one that comes again later does not turn it back.
        $edit('two', $now + 2000);
        $this->assertSame('three', $one->refresh()->body);

        // What belongs to a talk that was deleted is not kept anywhere.
        Chat::query()->delete();
        $edit('four', $now + 4000);
        $this->assertStringNotContainsString('four', (string) json_encode(DB::table('early_changes')->get()));
    }

    public function test_pictures_sent_together_are_taken_back_together(): void
    {
        $photo = fn (string $n) => ['type' => 'image', 'payload' => ['url' => "https://scontent.test/$n.jpg"]];
        $this->messenger(['message' => ['mid' => 'm1', 'attachments' => [$photo('a'), $photo('b'), $photo('c')]]]);
        $this->messenger(['message' => ['mid' => 'm10', 'attachments' => [$photo('d')]]]);
        $this->assertSame(4, ChatMessage::query()->whereNotNull('photo')->count());
        $this->messenger(['message' => ['mid' => 'm1', 'is_deleted' => true]]);
        $this->assertSame([3, 1], [ChatMessage::query()->where('kind', 'gone')->count(), ChatMessage::query()->whereNotNull('photo')->count()]);
        $this->assertSame(3, DB::table('lost_photos')->count());
    }

    /** A part of it can still be on its way when the buyer takes it back. */
    public function test_pictures_that_come_after_the_others_were_taken_back_go_too(): void
    {
        $this->messenger(['message' => ['mid' => 'm1', 'attachments' => [['type' => 'image', 'payload' => ['url' => 'https://scontent.test/a.jpg']]]]]);
        $this->messenger(['message' => ['mid' => 'm1', 'is_deleted' => true]]);
        $one = ChatMessage::query()->sole();
        ChatMessage::query()->insert(['shop_id' => $this->shop->id, 'chat_id' => $one->chat_id, 'outside_id' => 'm1#1', 'from_us' => false, 'kind' => 'photo', 'body' => 'late', 'state' => 'here']);
        $this->assertSame(['gone', 'gone'], ChatMessage::query()->pluck('kind')->all());
        Chat::query()->delete();
        $this->assertSame(0, DB::table('early_changes')->count());
    }

    public function test_words_of_an_early_change_are_kept_nowhere_once_the_message_is_here(): void
    {
        $this->messenger(['message_edit' => ['mid' => 'm1', 'text' => 'my address', 'num_edit' => 1]]);
        $this->assertSame(1, DB::table('early_changes')->count());
        $this->messenger(['message' => ['mid' => 'm1', 'text' => 'adress']]);
        $this->assertSame(['my address', 0], [ChatMessage::query()->sole()->body, DB::table('early_changes')->count()]);
        // One whose message never comes goes with the talk.
        $this->messenger(['message_edit' => ['mid' => 'm2', 'text' => 'my number', 'num_edit' => 1]]);
        Chat::query()->delete();
        $this->assertSame(0, DB::table('early_changes')->count());
    }

    public function test_a_message_of_a_new_talk_that_was_taken_back_before_it_came_is_not_shown(): void
    {
        $this->messenger(['message' => ['mid' => 'm1', 'text' => 'hi']]);
        Chat::query()->delete();
        $this->travel(5)->seconds();
        $this->messenger(['message' => ['mid' => 'm2', 'is_deleted' => true]]);
        $this->messenger(['message' => ['mid' => 'm2', 'text' => 'my secret']]);
        $this->assertSame(['gone'], ChatMessage::query()->pluck('kind')->all());
    }

    public function test_two_changes_within_a_second_end_with_the_second(): void
    {
        $now = now()->getTimestampMs();
        $this->messenger(['message' => ['mid' => 'm1', 'text' => 'one']], at: $now);
        foreach (['two' => 600, 'three' => 900] as $words => $later) {
            $this->messenger(['message_edit' => ['mid' => 'm1', 'text' => $words, 'num_edit' => 1]], at: $now + $later);
        }
        $this->assertSame('three', ChatMessage::query()->sole()->body);
    }

    public function test_an_older_ad_does_not_take_the_place_of_a_newer_one(): void
    {
        $now = now()->getTimestampMs();
        $this->messenger(['message' => ['mid' => 'm1', 'text' => 'hi', 'referral' => ['ad_id' => '120210000000066']]], at: $now);
        $this->messenger(['message' => ['mid' => 'm0', 'text' => 'hello', 'referral' => ['ad_id' => '120210000000055']]], at: $now - 60000);
        $this->assertSame('120210000000066', Chat::query()->sole()->ad_id);
    }

    public function test_every_kind_of_message_has_a_short_word(): void
    {
        foreach (['bn', 'en'] as $language) {
            foreach (['photo', 'voice', 'video', 'file', 'sticker', 'place', 'other', 'gone'] as $kind) {
                $this->assertNotSame("ui.inbox.short.$kind", __("ui.inbox.short.$kind", locale: $language));
            }
        }
    }

    public function test_the_picture_of_a_message_that_was_taken_back_goes_too(): void
    {
        $this->messenger(['message' => ['mid' => 'm1', 'attachments' => [['type' => 'image', 'payload' => ['url' => 'https://scontent.test/a.jpg']]]]]);
        $name = ChatMessage::query()->sole()->photo;
        $this->assertNotNull($name);
        $this->messenger(['message' => ['mid' => 'm1', 'is_deleted' => true]]);
        $this->assertSame([$name], DB::table('lost_photos')->pluck('name')->all());
    }

    public function test_somebody_who_writes_again_after_the_shop_deleted_the_talk_is_heard(): void
    {
        $this->messenger(['message' => ['mid' => 'm1', 'text' => 'hi']]);
        Chat::query()->delete();
        $this->travel(5)->seconds();
        $this->messenger(['message' => ['mid' => 'm2', 'text' => 'hi again']]);
        $this->assertSame(['hi again'], ChatMessage::query()->pluck('body')->all());
        $this->assertStringNotContainsString(self::BUYER, (string) json_encode(DB::table('gone_chats')->get()));
    }

    /** @param array<string, mixed> $row */
    #[TestWith(['chats', ['last_in' => '2030-01-01'], '42501'])]
    #[TestWith(['chat_messages', ['charged' => false], null])]
    #[TestWith(['chat_messages', ['body' => 'other words'], '42501'])]
    #[TestWith(['chat_messages', ['state' => 'failed'], 'PS006'])]
    #[TestWith(['gone_chats', ['gone_at' => '2020-01-01'], '42501'])]
    #[TestWith(['inbox_sent', ['sent' => 0], '42501'])]
    public function test_the_website_itself_may_not_change_what_was_said(string $table, array $row, ?string $code): void
    {
        $this->fromWhatsapp('w1', '8801819336200', self::SIGN);
        $code === null ?: $this->expectExceptionMessage($code);
        $this->assertSame(1, DB::table($table)->update($row));
    }
}
