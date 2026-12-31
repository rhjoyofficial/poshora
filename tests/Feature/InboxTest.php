<?php

namespace Tests\Feature;

use App\Modules\Accounts\Models\User;
use App\Modules\Ads\Models\Campaign;
use App\Modules\Ads\Models\SpendAccount;
use App\Modules\Inbox\Actions\SendReply;
use App\Modules\Inbox\Contracts\Mailbox;
use App\Modules\Inbox\InboxFailed;
use App\Modules\Inbox\Jobs\FetchPicture;
use App\Modules\Inbox\Models\Chat;
use App\Modules\Inbox\Models\ChatMessage;
use App\Modules\Inbox\Models\InboxLine;
use App\Modules\Inbox\Outside\MetaMailbox;
use App\Modules\Inbox\ReplyRefused;
use App\Modules\Returns\PrivatePhotos;
use App\Modules\Shops\Models\Shop;
use App\Support\StrangerSite;
use App\Support\Tenancy\Tenant;
use App\Support\Words;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as Sent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class InboxTest extends TestCase
{
    private const PAGE = '111000111';

    private const PHONE = '222000222';

    private const BUYER = '9988776655';

    private const SIGN = 'BD.13491208655302741918';

    private User $owner;

    private Shop $shop;

    protected function setUp(): void
    {
        parent::setUp();
        config(['poshora.inbox.secret' => 'app-secret', 'poshora.inbox.word' => 'our-word', 'poshora.inbox.address' => 'https://graph.test/v27.0', 'poshora.ads.meta' => 'https://graph.test/v27.0']);
        Storage::fake('private_photos');
        $this->owner = $this->person();
        $this->shop = $this->shop($this->owner);
        $this->enter();
        InboxLine::query()->create(['place' => 'messenger', 'outside_id' => self::PAGE, 'name' => 'Rongdhonu', 'secret' => 'page-key']);
        InboxLine::query()->create(['place' => 'whatsapp', 'outside_id' => self::PHONE, 'name' => '01712000001', 'secret' => 'phone-key']);
    }

    private function enter(?Shop $shop = null): void
    {
        app(Tenant::class)->enter($shop ?? $this->shop);
    }

    /**
     * @param  array<mixed>  $post
     * @return TestResponse<Response>
     */
    private function hear(array $post, ?string $sign = null): TestResponse
    {
        $text = (string) json_encode($post);
        app(Tenant::class)->forget();
        $answer = $this->call('POST', '/hooks/meta', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => $sign ?? 'sha256='.hash_hmac('sha256', $text, 'app-secret')], $text);
        $this->enter();

        return $answer;
    }

    /**
     * @param  array<mixed>  $event
     * @return TestResponse<Response>
     */
    private function messenger(array $event, bool $fromUs = false, string $page = self::PAGE, ?int $at = null): TestResponse
    {
        [$buyer, $us] = [['id' => self::BUYER], ['id' => $page]];

        return $this->hear(['object' => 'page', 'entry' => [['id' => $page, 'time' => 1, 'messaging' => [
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
            ['field' => $field, 'value' => ['messaging_product' => 'whatsapp', 'metadata' => ['display_phone_number' => '1', 'phone_number_id' => self::PHONE], ...$value]],
        ]]]]);
    }

    /**
     * @param  array<mixed>  $more
     * @return TestResponse<Response>
     */
    private function fromWhatsapp(string $id, ?string $phone, ?string $sign, array $more = ['type' => 'text', 'text' => ['body' => 'আছে?']]): TestResponse
    {
        return $this->whatsapp([
            'contacts' => [array_filter(['profile' => ['name' => 'Labonee'], 'wa_id' => $phone, 'user_id' => $sign])],
            'messages' => [array_filter(['from' => $phone, 'from_user_id' => $sign, 'id' => $id, 'timestamp' => (string) now()->timestamp]) + $more],
        ]);
    }

    private function reply(Chat $chat, string $text = 'জি, আছে।', ?string $key = null): ChatMessage
    {
        $message = app(SendReply::class)($chat->id, $text, $key ?? (string) Str::uuid(), 'Sabrina');
        // A job that has run leaves no shop open behind it.
        $this->enter();

        return $message->refresh();
    }

    public function test_the_door_opens_only_to_meta(): void
    {
        $ask = '/hooks/meta?hub.mode=subscribe&hub.challenge=1158201444&hub.verify_token=';
        $this->get($ask.'our-word')->assertOk()->assertContent('1158201444')->assertHeader('Content-Type', 'text/plain; charset=UTF-8');
        $this->get($ask.'other')->assertForbidden();
        $this->get('/hooks/meta?hub.mode=subscribe&hub.verify_token=our-word&hub.challenge=<script>')->assertForbidden();
        config(['poshora.inbox.word' => '']);
        $this->get($ask)->assertForbidden();

        $post = ['object' => 'page', 'entry' => [['id' => self::PAGE, 'messaging' => [['sender' => ['id' => self::BUYER], 'message' => ['mid' => 'm1', 'text' => 'x']]]]]];
        foreach (['', 'sha256=', 'sha256='.hash_hmac('sha256', (string) json_encode($post), 'wrong')] as $sign) {
            $this->hear($post, $sign)->assertUnauthorized();
        }
        config(['poshora.inbox.secret' => '']);
        $this->hear($post, 'sha256='.hash_hmac('sha256', (string) json_encode($post), ''))->assertNotFound();
        $this->enter();
        $this->assertSame(0, ChatMessage::query()->count());
    }

    public function test_a_message_is_kept_once_and_only_in_its_own_shop(): void
    {
        $other = $this->shop($this->person('+8801712000002', 'Rafi'), 'other');
        $this->enter($other);
        InboxLine::query()->create(['place' => 'messenger', 'outside_id' => '333000333', 'name' => 'Other', 'secret' => 'x']);

        $at = now()->subMinutes(5)->getTimestampMs();
        foreach ([1, 2] as $again) {
            $this->messenger(['message' => ['mid' => 'm1', 'text' => " লাল শাড়িটা আছে?\u{202E}\u{0000} "]], at: $at)->assertOk();
        }
        $chat = Chat::query()->sole();
        $this->assertSame([self::BUYER, 1, 'text', false], [$chat->person, $chat->unread, $chat->last_kind, $chat->last_from_us]);
        $this->assertSame(Words::clean('লাল শাড়িটা আছে?'), ChatMessage::query()->sole()->body);
        $this->assertTrue($chat->last_in?->equalTo($chat->last_at));

        // The same buyer at the page of another shop is another chat there.
        $this->messenger(['message' => ['mid' => 'm2', 'text' => 'other shop']], page: '333000333')->assertOk();
        $this->assertSame(1, ChatMessage::query()->count());
        $this->enter($other);
        $this->assertSame('other shop', ChatMessage::query()->sole()->body);

        // One post for both shops, one page that nobody has, and things nobody understands.
        $this->hear(['object' => 'page', 'entry' => [
            ['id' => '999000999', 'messaging' => [['sender' => ['id' => '5'], 'timestamp' => 1, 'message' => ['mid' => 'm3', 'text' => 'nobody']]]],
            'junk', ['id' => self::PAGE, 'messaging' => ['junk', ['sender' => 'x'], ['sender' => ['id' => self::BUYER], 'message' => ['mid' => ['x']]], ['sender' => ['id' => self::BUYER], 'message' => ['mid' => 'm4', 'text' => 'mine']]]],
            ['id' => '333000333', 'messaging' => [['sender' => ['id' => self::BUYER], 'message' => ['mid' => 'm5', 'text' => 'theirs']]]],
        ]])->assertOk();
        $this->assertSame(['m1', 'm4'], ChatMessage::query()->orderBy('id')->pluck('outside_id')->all());
        foreach ([[], ['object' => 'user'], ['object' => 'page', 'entry' => 'x']] as $post) {
            $this->hear($post)->assertOk();
        }
    }

    public function test_the_last_word_and_the_window_follow_the_time_of_the_message(): void
    {
        $this->messenger(['message' => ['mid' => 'new', 'text' => 'new']], at: now()->subHour()->getTimestampMs());
        $this->messenger(['message' => ['mid' => 'old', 'text' => 'old']], at: now()->subHours(30)->getTimestampMs());
        $chat = Chat::query()->sole();
        $this->assertSame(['new', 2], [$chat->last_text, $chat->unread]);
        $this->assertEqualsWithDelta(60, $chat->last_in?->diffInMinutes(now()), 1);

        // Answered in Messenger itself: it stands here too, and nobody has to read it again.
        $this->messenger(['message' => ['mid' => 'echo', 'text' => 'answer', 'is_echo' => true, 'app_id' => 26390203743090]], true);
        $chat->refresh();
        $this->assertSame(['answer', true, 0], [$chat->last_text, $chat->last_from_us, $chat->unread]);
        $this->assertEqualsWithDelta(60, $chat->last_in?->diffInMinutes(now()), 1, 'our own words do not open the window');

        // A clock in the future does not keep it open.
        $this->messenger(['message' => ['mid' => 'far', 'text' => 'far']], at: now()->addYear()->getTimestampMs());
        $this->assertLessThan(5, abs((float) $chat->refresh()->last_in?->diffInSeconds(now())));
    }

    public function test_an_answer_goes_once_and_its_echo_is_the_same_message(): void
    {
        $this->app->bind(Mailbox::class, MetaMailbox::class);
        Http::fake(['graph.test/v27.0/'.self::PAGE.'/messages' => Http::response(['recipient_id' => self::BUYER, 'message_id' => 'out-1']), '*' => Http::response([], 404)]);
        $this->messenger(['message' => ['mid' => 'm1', 'text' => 'দাম কত?']]);
        $chat = Chat::query()->sole();
        $key = (string) Str::uuid();
        foreach ([1, 2] as $again) {
            $this->assertSame('sent', $this->reply($chat, '950 টাকা', $key)->state);
            $this->enter();
        }
        Http::assertSent(fn (Sent $sent) => $sent->url() === 'https://graph.test/v27.0/'.self::PAGE.'/messages' && $sent->hasHeader('Authorization', 'Bearer page-key')
            && $sent->data() === ['recipient' => ['id' => self::BUYER], 'messaging_type' => 'RESPONSE', 'message' => ['text' => '950 টাকা', 'metadata' => $key]]);
        $this->assertCount(1, Http::recorded(fn (Sent $sent) => str_ends_with($sent->url(), '/messages')));

        $this->messenger(['message' => ['mid' => 'out-1', 'text' => '950 টাকা', 'is_echo' => true, 'metadata' => $key]], true);
        $this->assertSame(2, ChatMessage::query()->count());

        $this->messenger(['delivery' => ['mids' => ['out-1'], 'watermark' => now()->getTimestampMs()]]);
        $this->assertSame('delivered', ChatMessage::query()->where('from_us', true)->sole()->state);
        $this->messenger(['read' => ['watermark' => now()->addSecond()->getTimestampMs()]]);
        $this->messenger(['delivery' => ['mids' => ['out-1'], 'watermark' => now()->getTimestampMs()]]);
        $this->assertSame('read', ChatMessage::query()->where('from_us', true)->sole()->state);
    }

    public function test_an_echo_that_is_faster_than_the_answer_settles_it(): void
    {
        $this->messenger(['message' => ['mid' => 'm1', 'text' => 'hi']]);
        Queue::fake();
        $message = $this->reply(Chat::query()->sole());
        $this->assertSame('sending', $message->state);
        $this->messenger(['message' => ['mid' => 'out-9', 'text' => 'x', 'is_echo' => true, 'metadata' => $message->once_key]], true);
        $this->assertSame(['sent', 'out-9', 2], [$message->refresh()->state, $message->outside_id, ChatMessage::query()->count()]);
    }

    /** @return iterable<string, array{array<mixed>|null, int, string, string|null}> */
    public static function answers(): iterable
    {
        yield 'too late' => [['error' => ['code' => 10, 'error_subcode' => 2018278]], 400, 'failed', 'closed'];
        yield 'too late, WhatsApp' => [['error' => ['code' => 131047]], 400, 'failed', 'closed'];
        yield 'nothing to pay with' => [['error' => ['code' => 131042]], 400, 'failed', 'money'];
        yield 'key' => [['error' => ['code' => 190]], 401, 'failed', 'keys'];
        yield 'busy' => [['error' => ['code' => 613]], 400, 'failed', 'away'];
        yield 'no' => [['error' => ['code' => 100]], 400, 'failed', 'refused'];
        yield 'fell over' => [['error' => ['code' => 2]], 500, 'unsure', 'unsure'];
        yield 'said nothing' => [[], 200, 'unsure', 'unsure'];
    }

    /** @param array<mixed>|null $body */
    #[DataProvider('answers')]
    public function test_what_they_say_is_what_the_page_says(?array $body, int $status, string $state, ?string $fault): void
    {
        $this->app->bind(Mailbox::class, MetaMailbox::class);
        Http::fake(['*/messages' => Http::response($body ?? [], $status), '*' => Http::response([], 404)]);
        $this->messenger(['message' => ['mid' => 'm1', 'text' => 'hi']]);
        $message = $this->reply(Chat::query()->sole());
        $this->enter();
        $this->assertSame([$state, $fault], [$message->refresh()->state, $message->fault]);
        $this->assertSame($fault === 'keys' ? 'refused' : 'ok', InboxLine::query()->where('place', 'messenger')->sole()->state);
    }

    public function test_a_line_that_broke_is_unsure_and_one_that_never_opened_is_not(): void
    {
        $this->app->bind(Mailbox::class, MetaMailbox::class);
        Http::fake(fn () => throw new ConnectionException('timeout'));
        $this->messenger(['message' => ['mid' => 'm1', 'text' => 'hi']]);
        $chat = Chat::query()->sole();
        $this->assertSame('unsure', $this->reply($chat)->state);
        $never = new ConnectException('no line', new Request('POST', '/'));
        Http::swap(new Factory);
        Http::fake(fn () => throw new ConnectionException('no line', 0, $never));
        $message = $this->reply($chat);
        $this->assertSame(['failed', 'away'], [$message->state, $message->fault]);
    }

    public function test_after_a_day_of_silence_nothing_can_be_written(): void
    {
        $this->messenger(['message' => ['mid' => 'm1', 'text' => 'hi']], at: now()->subHours(24)->subMinute()->getTimestampMs());
        try {
            $this->reply(Chat::query()->sole());
            $this->fail('It was sent.');
        } catch (ReplyRefused $e) {
            $this->assertSame('closed', $e->why);
        }
        $this->assertSame(1, ChatMessage::query()->count());
        $this->messenger(['message' => ['mid' => 'm2', 'text' => 'still here?']]);
        $this->assertSame('sent', $this->reply(Chat::query()->sole())->state);
    }

    public function test_whatsapp_answers_that_cost_money_wait_for_the_owner(): void
    {
        $this->fromWhatsapp('w1', '8801711223344', self::SIGN);
        $chat = Chat::query()->sole();
        $line = InboxLine::query()->where('place', 'whatsapp')->sole();
        $row = ['shop_id' => $this->shop->id, 'chat_id' => $chat->id, 'from_us' => true, 'kind' => 'text', 'body' => 'x', 'state' => 'sent'];
        ChatMessage::query()->insert(array_map(fn () => [...$row, 'once_key' => (string) Str::uuid(), 'created_at' => now()], range(1, 999)));
        // Last month, failed ones and those from the phone itself do not count.
        ChatMessage::query()->insert([[...$row, 'once_key' => (string) Str::uuid(), 'created_at' => now()->subDays(40), 'outside_id' => 'a'], [...$row, 'once_key' => (string) Str::uuid(), 'created_at' => now(), 'outside_id' => 'b', 'state' => 'failed'], [...$row, 'once_key' => null, 'created_at' => now(), 'outside_id' => 'c']]);
        $this->assertSame(999, SendReply::sentThisMonth($line));

        $this->assertSame('sent', $this->reply($chat)->state);
        $this->enter();
        try {
            $this->reply($chat);
            $this->fail('It was sent.');
        } catch (ReplyRefused $e) {
            $this->assertSame('paid', $e->why);
        }
        // Neither a deleted chat nor taking the number off and on makes room for more.
        $chat->delete();
        $this->assertSame(1000, SendReply::sentThisMonth($line));
        $line->delete();
        $line = InboxLine::query()->create(['place' => 'whatsapp', 'outside_id' => self::PHONE, 'name' => '01712000001', 'secret' => 'phone-key']);
        $this->fromWhatsapp('w2', '8801711223344', self::SIGN);
        $chat = Chat::query()->sole();
        try {
            $this->reply($chat);
            $this->fail('It was sent.');
        } catch (ReplyRefused $e) {
            $this->assertSame('paid', $e->why);
        }
        $line->update(['paid_ok' => true]);
        $this->assertSame('sent', $this->reply($chat)->state);
    }

    public function test_a_whatsapp_buyer_is_known_by_sign_or_number_and_stays_one_chat(): void
    {
        $this->app->bind(Mailbox::class, MetaMailbox::class);
        Http::fake(['*/messages' => Http::sequence()->push(['messages' => [['id' => 'o1']]])->push(['messages' => [['id' => 'o2']]])]);

        $this->fromWhatsapp('w1', '8801711223344', null);
        $chat = Chat::query()->sole();
        $this->assertSame(['+8801711223344', '+8801711223344', 'Labonee'], [$chat->person, $chat->phone, $chat->name]);
        $this->fromWhatsapp('w2', '8801711223344', self::SIGN);
        $this->fromWhatsapp('w3', null, self::SIGN);
        $chat = Chat::query()->sole();
        $this->assertSame([self::SIGN, '+8801711223344', 3], [$chat->person, $chat->phone, $chat->unread]);
        $key = $this->reply($chat)->once_key;
        $this->enter();
        Http::assertSent(fn (Sent $sent) => ($sent['recipient'] ?? null) === self::SIGN && ! isset($sent['to']) && $sent['biz_opaque_callback_data'] === $key && $sent['text']['body'] === 'জি, আছে।');

        // Another person got the number, and one hides it.
        $this->fromWhatsapp('w4', '8801711223344', 'BD.2');
        $this->fromWhatsapp('w5', null, 'BD.3');
        $this->assertSame(3, Chat::query()->count());
        $this->assertSame([null, '+8801711223344'], [$chat->refresh()->phone, Chat::query()->where('person', 'BD.2')->sole()->phone]);
        $this->reply(Chat::query()->where('person', 'BD.3')->sole());
        $this->enter();
        Http::assertSent(fn (Sent $sent) => ($sent['recipient'] ?? null) === 'BD.3' && ! isset($sent['to']));

        // Written in the WhatsApp app on the phone.
        $this->whatsapp(['message_echoes' => [['from' => '880', 'to' => '8801711223344', 'to_user_id' => self::SIGN, 'id' => 'e1', 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => 'from the phone']]]], 'smb_message_echoes');
        $this->assertSame('from the phone', $chat->refresh()->last_text);
        $this->assertSame(3, Chat::query()->count());
    }

    public function test_whatsapp_says_what_became_of_an_answer_and_whether_it_cost(): void
    {
        $this->fromWhatsapp('w1', '8801711223344', self::SIGN);
        Queue::fake();
        $message = $this->reply(Chat::query()->sole());
        // The news can come before we know their number of it.
        $status = fn (string $state, array $more = []) => $this->whatsapp(['statuses' => [['id' => 'o1', 'status' => $state, 'timestamp' => '1', 'biz_opaque_callback_data' => $message->once_key, ...$more]]]);
        $status('sent', ['pricing' => ['billable' => false, 'type' => 'free_customer_service', 'category' => 'service']]);
        $this->assertSame(['sent', false], [$message->refresh()->state, $message->charged]);
        $status('delivered', ['pricing' => ['type' => 'regular', 'category' => 'service']]);
        $this->assertSame(['delivered', true], [$message->refresh()->state, $message->charged]);

        $late = $this->reply(Chat::query()->sole());
        $this->whatsapp(['statuses' => [['id' => 'o2', 'status' => 'failed', 'biz_opaque_callback_data' => $late->once_key, 'errors' => [['code' => 131047]]]]]);
        $this->assertSame(['failed', 'closed'], [$late->refresh()->state, $late->fault]);
        $this->assertSame('delivered', $message->refresh()->state);
    }

    public function test_pictures_are_copied_and_go_with_their_chat(): void
    {
        $picture = imagecreatetruecolor(2000, 1000);
        ob_start();
        imagejpeg($picture ?: throw new \RuntimeException);
        $bytes = (string) ob_get_clean();
        $this->app->bind(Mailbox::class, MetaMailbox::class);
        $this->app->bind(StrangerSite::class, fn () => new StrangerSite(fn () => ['157.240.1.1'], 0));
        Http::fake([
            'scontent.test/bad.jpg' => Http::response('<html>', 200, ['Content-Type' => 'image/jpeg']), 'scontent.test/*' => Http::response($bytes),
            'graph.test/v27.0/555000555*' => Http::response(['url' => 'https://lookaside.fbsbx.com/whatsapp?mid=1']), 'graph.test/v27.0/666000666*' => Http::response(['url' => 'https://evil.test/x']),
            'lookaside.fbsbx.com/*' => Http::response($bytes), '*' => Http::response([], 404),
        ]);
        $photo = fn (string $url) => ['attachments' => [['type' => 'image', 'payload' => ['url' => $url]]]];
        $this->messenger(['message' => ['mid' => 'm1', ...$photo('https://scontent.test/a.jpg')]]);
        $this->messenger(['message' => ['mid' => 'm2', ...$photo('https://scontent.test/bad.jpg')]]);
        $this->messenger(['message' => ['mid' => 'm3', ...$photo('https://127.0.0.1/a.jpg')]]);
        $this->messenger(['message' => ['mid' => 'm4', ...$photo('file:///etc/passwd')]]);
        $this->messenger(['message' => ['mid' => 'm5', 'attachments' => [['type' => 'audio', 'payload' => ['url' => 'https://scontent.test/a.mp4']]]]]);
        $this->fromWhatsapp('w1', '8801711223344', self::SIGN, ['type' => 'image', 'image' => ['id' => '555000555', 'caption' => 'এটা']]);
        $this->fromWhatsapp('w2', '8801711223344', self::SIGN, ['type' => 'image', 'image' => ['id' => '666000666']]);

        $kept = ChatMessage::query()->whereNotNull('photo')->orderBy('id')->get();
        $this->assertSame(['m1', 'w1'], $kept->pluck('outside_id')->all());
        $this->assertSame(0, ChatMessage::query()->whereNotNull('photo_from')->where('outside_id', '<>', 'm3')->count());
        $this->assertSame(['voice', null], [($voice = ChatMessage::query()->where('outside_id', 'm5')->sole())->kind, $voice->photo]);
        Http::assertSent(fn (Sent $sent) => str_contains($sent->url(), 'lookaside') && $sent->hasHeader('Authorization', 'Bearer phone-key'));
        Http::assertNotSent(fn (Sent $sent) => str_contains($sent->url(), 'evil') || (str_contains($sent->url(), 'scontent') && $sent->hasHeader('Authorization')));
        [$width] = getimagesizefromstring((string) app(PrivatePhotos::class)->read((string) $kept[0]->photo)) ?: [0];
        $this->assertSame(1200, $width);

        Chat::query()->where('person', self::BUYER)->sole()->delete();
        app(PrivatePhotos::class)->dropLost();
        $this->assertNull(app(PrivatePhotos::class)->read((string) $kept[0]->photo));
        $this->assertNotNull(app(PrivatePhotos::class)->read((string) $kept[1]->photo));
        $this->assertSame(0, DB::table('lost_photos')->count());
    }

    public function test_a_picture_of_a_chat_that_was_cleared_meanwhile_leaves_no_file(): void
    {
        Queue::fake();
        $this->messenger(['message' => ['mid' => 'm1', 'attachments' => [['type' => 'image', 'payload' => ['url' => 'https://scontent.test/a.jpg']]]]]);
        $id = ChatMessage::query()->sole()->id;
        $this->app->instance(Mailbox::class, new class implements Mailbox
        {
            public function send(InboxLine $line, Chat $chat, string $text, string $key): string
            {
                throw new InboxFailed('away');
            }

            public function picture(InboxLine $line, string $from): string
            {
                Chat::query()->delete();
                ob_start();
                imagejpeg(imagecreatetruecolor(40, 40) ?: throw new InboxFailed('away'));

                return (string) ob_get_clean();
            }

            public function nameOf(InboxLine $line, string $person): ?string
            {
                return null;
            }
        });
        app()->call([new FetchPicture($this->shop->id, $id), 'handle']);
        $this->assertSame([], Storage::disk('private_photos')->allFiles());
    }

    public function test_the_ad_that_opened_a_chat_gives_it_its_campaign_and_the_name_is_asked(): void
    {
        SpendAccount::query()->create(['place' => 'meta', 'code' => '12345', 'secret' => 'ads-key', 'key_end' => 'skey', 'rate' => '125']);
        $this->app->bind(Mailbox::class, MetaMailbox::class);
        config(['poshora.ads.driver' => 'real']);
        Http::fake([
            'graph.test/v27.0/'.self::BUYER.'*' => Http::response(['first_name' => 'Nusrat', 'last_name' => 'Jahan']),
            'graph.test/v27.0/120210000000055*' => Http::response(['account_id' => '12345', 'campaign' => ['id' => '120210000000001', 'name' => 'Eid']]),
            'graph.test/v27.0/120210000000066*' => Http::response(['account_id' => '99999', 'campaign' => ['id' => '120210000000002', 'name' => 'Not ours']]),
        ]);
        $this->messenger(['message' => ['mid' => 'm1', 'text' => 'hi', 'referral' => ['source' => 'ADS', 'ad_id' => '120210000000055']]]);
        $chat = Chat::query()->sole();
        $this->assertSame(['Nusrat Jahan', 'Eid'], [$chat->name, Campaign::query()->findOrFail($chat->campaign_id)->name]);
        $this->messenger(['message' => ['mid' => 'm2', 'text' => 'hi', 'referral' => ['source' => 'ADS', 'ad_id' => '120210000000066']]]);
        $this->assertSame(1, Campaign::query()->count());
    }

    public function test_half_a_year_of_silence_ends_a_chat_and_a_page_belongs_to_one_shop(): void
    {
        $this->messenger(['message' => ['mid' => 'm1', 'text' => 'old']], at: now()->subDays(181)->getTimestampMs());
        $this->fromWhatsapp('w1', '8801711223344', self::SIGN);
        app(Tenant::class)->forget();
        DB::select('select forget_chats()');
        $this->enter();
        $this->assertSame(self::SIGN, Chat::query()->sole()->person);

        $this->enter($this->shop($this->person('+8801712000002', 'Rafi'), 'other'));
        $this->expectExceptionMessage('inbox_lines_place_outside_id_unique');
        InboxLine::query()->create(['place' => 'messenger', 'outside_id' => self::PAGE, 'name' => 'Stolen', 'secret' => 'x']);
    }
}
