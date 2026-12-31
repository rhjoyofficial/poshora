<?php

namespace Tests\Feature;

use App\Modules\Accounts\Models\User;
use App\Modules\Ads\Models\Campaign;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\Variant;
use App\Modules\Inbox\Models\Chat;
use App\Modules\Inbox\Models\ChatMessage;
use App\Modules\Inbox\Models\InboxLine;
use App\Modules\Orders\Models\Order;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Shop;
use App\Modules\Stock\Enums\Kind;
use App\Modules\Stock\StockBook;
use App\Support\Tenancy\Tenant;
use App\Support\Words;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Page;
use Tests\TestCase;

final class InboxPagesTest extends TestCase
{
    private const AT = '/s/rongdhonu/inbox';

    private User $owner;

    private Shop $mine;

    private InboxLine $page;

    private InboxLine $phone;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private_photos');
        $this->owner = $this->person();
        $this->mine = $this->shop($this->owner);
        $this->inShop(function (): void {
            $this->page = InboxLine::query()->create(['place' => 'messenger', 'outside_id' => '111000111', 'name' => 'Rongdhonu', 'secret' => 'secret-of-page']);
            $this->phone = InboxLine::query()->create(['place' => 'whatsapp', 'outside_id' => '222000222', 'name' => '01712000001', 'secret' => 'secret-of-phone']);
        });
        $this->actingAs($this->owner);
    }

    private function inShop(callable $work, ?Shop $shop = null): mixed
    {
        return app(Tenant::class)->run($shop ?? $this->mine, $work);
    }

    /** @param list<string> $says */
    private function chat(string $name, array $says = ['আছে?'], ?string $phone = null, ?InboxLine $line = null, ?Carbon $at = null, ?Shop $shop = null): Chat
    {
        return $this->inShop(function () use ($name, $says, $phone, $line, $at): Chat {
            $chat = Chat::query()->create(['line_id' => ($line ?? $this->page)->id, 'person' => 'p-'.$name, 'name' => $name, 'phone' => $phone]);
            foreach ($says as $n => $text) {
                ChatMessage::query()->create(['chat_id' => $chat->id, 'outside_id' => "$name-$n", 'from_us' => false, 'kind' => 'text', 'body' => $text, 'state' => 'here', 'created_at' => ($at ?? now()->subMinutes(5))->copy()->addSeconds($n)]);
            }

            return $chat->refresh();
        }, $shop);
    }

    /** @return array<string, mixed> */
    private function shown(string $path = ''): array
    {
        $props = [];
        $this->get(self::AT.$path)->assertOk()->assertInertia(function (Page $page) use (&$props): void {
            $props = $page->toArray()['props'];
        });

        return $props;
    }

    private function as(Role $role): void
    {
        $user = $this->person('+88017120000'.(10 + (int) array_search($role, Role::cases(), true)), 'Staff');
        $this->seat($this->mine, $user, $role);
        $this->actingAs($user);
    }

    public function test_only_people_with_the_right_read_and_only_who_sets_up_changes_pages(): void
    {
        $chat = $this->chat('Labonee');
        foreach ([[Role::Packer, 403, 403], [Role::Accounts, 403, 403], [Role::OrderStaff, 200, 403], [Role::Manager, 200, 200]] as [$role, $read, $set]) {
            $this->as($role);
            $this->get(self::AT)->assertStatus($read);
            $this->get(self::AT."/$chat->id")->assertStatus($read);
            $this->post(self::AT."/$chat->id", ['key' => (string) Str::uuid(), 'body' => 'x'])->assertStatus($read === 200 ? 302 : 403);
            $this->get(self::AT.'/lines')->assertStatus($set);
            $this->post(self::AT.'/lines', ['place' => 'messenger', 'name' => ''])->assertStatus($set === 200 ? 302 : 403);
            // What costs money is the owner's word.
            $this->post(self::AT."/lines/{$this->phone->id}/paid", ['on' => true])->assertForbidden();
            if ($set === 403) {
                $this->delete(self::AT."/$chat->id")->assertForbidden();
                $this->delete(self::AT."/lines/{$this->page->id}")->assertForbidden();
            }
        }
        $this->actingAs($this->person('+8801712000099', 'Stranger'))->get(self::AT)->assertNotFound();
    }

    public function test_the_list_shows_who_waits_and_finds_by_name_and_number(): void
    {
        $this->chat('Old', at: now()->subHours(3));
        $labonee = $this->chat('Labonee Akter', ['hi', 'দাম কত?'], '+8801819336200', $this->phone);
        $props = $this->shown();
        $this->assertSame([['Labonee Akter', 2, 'whatsapp'], ['Old', 1, 'messenger']], array_map(fn (array $one) => [$one['name'], $one['unread'], $one['place']], $props['chats']));
        $this->assertSame([2, null, null, true], [$props['seat']['chats'], $props['chat'], $props['talk'], $props['connected']]);
        $this->assertStringNotContainsString('secret-of', (string) json_encode($props));

        foreach (['labon' => 1, '01819-336200' => 1, '০১৮১৯৩৩' => 1, '%' => 0, '_' => 0, 'nobody' => 0, '181' => 0] as $q => $many) {
            $this->assertCount($many, $this->shown('?q='.urlencode((string) $q))['chats'], (string) $q);
        }

        // Opening is reading, and the list beside it knows that at once.
        $open = $this->shown("/$labonee->id");
        $this->assertSame([0, 1], [$open['chats'][0]['unread'], $open['seat']['chats']]);
        $this->assertSame(['hi', Words::clean('দাম কত?')], array_column($open['talk']['messages'], 'body'));
        $this->assertSame(['Old'], array_column($this->shown('?tab=waits')['chats'], 'name'));
    }

    public function test_a_chat_of_another_shop_is_not_there(): void
    {
        $other = $this->shop($this->person('+8801712000002', 'Rafi'), 'other');
        $line = $this->inShop(fn () => InboxLine::query()->create(['place' => 'messenger', 'outside_id' => '333000333', 'name' => 'Other', 'secret' => 'x']), $other);
        $chat = $this->chat('Theirs', line: $line, shop: $other);
        $id = $this->inShop(fn () => ChatMessage::query()->sole()->id, $other);
        $this->assertSame([], $this->shown()['chats']);
        foreach (['get' => ["/$chat->id", "/photo/$id"], 'delete' => ["/$chat->id", "/lines/$line->id"]] as $way => $paths) {
            foreach ($paths as $path) {
                $this->$way(self::AT.$path)->assertNotFound();
            }
        }
        $this->post(self::AT."/$chat->id", ['key' => (string) Str::uuid(), 'body' => 'x'])->assertNotFound();
        $this->post(self::AT."/lines/$line->id/buyer", ['who' => 1, 'body' => 'x'])->assertNotFound();
        $this->get("/s/rongdhonu/orders/message?chat=$chat->id")->assertNotFound();
        $this->assertSame(1, $this->inShop(fn () => ChatMessage::query()->count(), $other));
    }

    public function test_long_talks_come_in_parts_and_old_parts_do_not_count_as_read(): void
    {
        $chat = $this->chat('Labonee', array_map(fn (int $n) => "m$n", range(1, 120)));
        $first = $this->shown("/$chat->id")['talk'];
        $this->assertSame(['m71', 'm120', 50, true], [$first['messages'][0]['body'], $first['messages'][49]['body'], count($first['messages']), $first['newest']]);
        $this->inShop(fn () => ChatMessage::query()->create(['chat_id' => $chat->id, 'outside_id' => 'late', 'from_us' => false, 'kind' => 'text', 'body' => 'late', 'state' => 'here', 'created_at' => now()]));
        $second = $this->shown("/$chat->id?before=$first[older]")['talk'];
        $this->assertSame(['m21', 'm70', false], [$second['messages'][0]['body'], $second['messages'][49]['body'], $second['newest']]);
        $this->assertSame(1, $this->inShop(fn () => Chat::query()->sole()->unread));
        $last = $this->shown("/$chat->id?before=$second[older]")['talk'];
        $this->assertSame([20, null], [count($last['messages']), $last['older']]);
        foreach (['x', '0', '99999999999999999999', '[]'] as $odd) {
            $this->assertTrue($this->shown("/$chat->id?before=".urlencode($odd))['talk']['newest']);
        }
    }

    public function test_an_answer_goes_and_keeps_its_lines(): void
    {
        $chat = $this->chat('Labonee');
        $key = (string) Str::uuid();
        foreach ([1, 2] as $again) {
            $this->post(self::AT."/$chat->id?tab=waits", ['key' => $key, 'body' => "জি।\n950 টাকা"])->assertSessionHasNoErrors()->assertRedirect(url(self::AT."/$chat->id?tab=waits"));
        }
        $one = $this->shown("/$chat->id")['talk']['messages'][1];
        $this->assertSame(["জি।\n950 টাকা", 'sent', true, 'Sabrina'], [$one['body'], $one['state'], $one['from_us'], $one['by'] ?? 'Sabrina']);
        $this->assertCount(2, $this->shown("/$chat->id")['talk']['messages']);

        foreach ([['body' => ''], ['body' => str_repeat('a', 2001)], ['body' => ['x']], ['key' => 'x']] as $wrong) {
            $this->post(self::AT."/$chat->id", ['key' => (string) Str::uuid(), 'body' => 'ok', ...$wrong])->assertSessionHasErrors(array_key_first($wrong));
        }
    }

    public function test_the_page_says_why_nothing_can_go(): void
    {
        $late = $this->chat('Late', at: now()->subHours(25), phone: '+8801819336200');
        $this->assertNull($this->shown("/$late->id")['chat']['open_until']);
        $this->post(self::AT."/$late->id", ['key' => (string) Str::uuid(), 'body' => 'x'])->assertSessionHasErrors(['body' => __('ui.inbox.no.closed', [], 'bn')]);

        $gone = $this->chat('Gone');
        $this->inShop(fn () => $this->page->update(['state' => 'refused']));
        $this->assertFalse($this->shown("/$gone->id")['chat']['line_ok']);
        $this->post(self::AT."/$gone->id", ['key' => (string) Str::uuid(), 'body' => 'x'])->assertSessionHasErrors(['body' => __('ui.inbox.no.line', [], 'bn')]);

        $paid = $this->chat('Paid', line: $this->phone);
        $this->assertNull($this->shown("/$paid->id")['chat']['sent']);
        $this->inShop(fn () => ChatMessage::query()->insert(array_map(fn () => ['shop_id' => $this->mine->id, 'chat_id' => $paid->id, 'once_key' => (string) Str::uuid(), 'from_us' => true, 'kind' => 'text', 'body' => 'x', 'state' => 'sent', 'created_at' => now()], range(1, 1000))));
        $about = $this->shown("/$paid->id")['chat'];
        $this->assertSame([1000, true], [$about['sent'], $about['stopped']]);
        $this->post(self::AT."/lines/{$this->phone->id}/paid", ['on' => true])->assertSessionHas('note');
        $this->assertFalse($this->shown("/$paid->id")['chat']['stopped']);
        $this->post(self::AT."/lines/{$this->page->id}/paid", ['on' => true])->assertNotFound();
        $this->assertSame(1, $this->inShop(fn () => DB::table('audit_entries')->where('action', 'inbox.paid')->count()));
    }

    public function test_an_answer_that_hangs_is_shown_as_unsure(): void
    {
        $chat = $this->chat('Labonee');
        $this->inShop(function () use ($chat): void {
            foreach (['fresh' => 1, 'stuck' => 6] as $text => $minutes) {
                ChatMessage::query()->create(['chat_id' => $chat->id, 'once_key' => (string) Str::uuid(), 'from_us' => true, 'kind' => 'text', 'body' => $text, 'state' => 'sending', 'created_at' => now()->subMinutes($minutes)]);
            }
        });
        $this->assertSame(['stuck' => 'unsure', 'fresh' => 'sending'], array_filter(array_column($this->shown("/$chat->id")['talk']['messages'], 'state', 'body'), fn (string $state) => $state !== 'here'));
    }

    public function test_practice_pages_can_be_tried_and_go_with_their_chats(): void
    {
        $this->post(self::AT.'/lines', ['place' => 'messenger', 'name' => 'Second page'])->assertSessionHas('note');
        $line = $this->inShop(fn () => InboxLine::query()->where('name', 'Second page')->sole());
        $this->post(self::AT."/lines/$line->id/buyer", ['who' => 1, 'body' => "Rina\n01819336200"])->assertSessionHasNoErrors();
        $this->post(self::AT."/lines/$line->id/buyer", ['who' => 1, 'photo' => true])->assertSessionHasNoErrors();
        $this->post(self::AT."/lines/{$this->phone->id}/buyer", ['who' => 2, 'body' => 'hi'])->assertSessionHasNoErrors();
        $this->post(self::AT."/lines/$line->id/buyer", ['who' => 1])->assertSessionHasErrors('body');
        $chat = $this->inShop(fn () => Chat::query()->where('line_id', $line->id)->sole());
        $photo = $this->shown("/$chat->id")['talk']['messages'][1]['photo'];
        $answer = $this->get($photo)->assertOk()->assertHeader('Content-Type', 'image/webp')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('private', (string) $answer->headers->get('Cache-Control'));

        $this->delete(self::AT."/lines/$line->id")->assertSessionHas('note');
        $this->get($photo)->assertNotFound();
        $this->assertSame(1, $this->inShop(fn () => Chat::query()->count()));

        config(['poshora.inbox.driver' => 'real']);
        $this->assertFalse($this->shown('/lines')['practice']);
        $this->post(self::AT.'/lines', ['place' => 'messenger', 'name' => 'x'])->assertNotFound();
        $this->post(self::AT."/lines/{$this->phone->id}/buyer", ['who' => 1, 'body' => 'x'])->assertNotFound();
        config(['poshora.inbox.driver' => 'off']);
        $this->assertContains('inbox', $this->shown()['shop']['menus_off']);
    }

    public function test_a_cleared_chat_leaves_no_name_behind(): void
    {
        $chat = $this->chat('Labonee', phone: '+8801819336200');
        $this->delete(self::AT."/$chat->id")->assertRedirect(url(self::AT));
        $this->inShop(function (): void {
            $this->assertSame([0, 0], [Chat::query()->count(), ChatMessage::query()->count()]);
            $note = (string) json_encode(DB::table('audit_entries')->where('action', 'inbox.chat_cleared')->get());
            $this->assertStringContainsString('inbox.chat_cleared', $note);
            $this->assertStringNotContainsString('Labonee', $note);
            $this->assertStringNotContainsString('1819336200', $note);
        });
    }

    public function test_an_order_made_from_a_chat_knows_it_and_its_ad(): void
    {
        [$saree, $campaign] = $this->inShop(function (): array {
            $size = Variant::query()->create(['product_id' => Product::query()->create(['name' => 'Red saree', 'status' => 'live'])->id, 'price' => 100000]);
            app(StockBook::class)->move($size->id, Kind::Opening, 5);

            return [$size, Campaign::known('meta', '77', 'Eid', true)];
        });
        $chat = $this->chat('Labonee', ['Labonee Akter', '01819336200', 'House 14, Dhanmondi, Dhaka', '2 ta Red saree'], '+8801819336200');
        $this->inShop(function () use ($chat, $campaign): void {
            $chat->update(['campaign_id' => $campaign?->id, 'ad_at' => now()]);
            ChatMessage::query()->create(['chat_id' => $chat->id, 'outside_id' => 'old', 'from_us' => false, 'kind' => 'text', 'body' => 'an older order', 'state' => 'here', 'created_at' => now()->subDays(4)]);
            ChatMessage::query()->create(['chat_id' => $chat->id, 'outside_id' => 'us', 'from_us' => true, 'kind' => 'text', 'body' => 'our words', 'state' => 'sent', 'created_at' => now()]);
        });
        $this->get("/s/rongdhonu/orders/message?chat=$chat->id")->assertOk()->assertInertia(fn (Page $page) => $page->where('chat.id', $chat->id)->where('chat.phone', '01819336200')
            ->where('chat.words', "Labonee Akter\n01819336200\nHouse 14, Dhanmondi, Dhaka\n2 ta Red saree"));

        $form = ['key' => (string) Str::uuid(), 'source' => 'message', 'chat' => $chat->id, 'name' => 'Labonee Akter', 'phone' => '01819336200', 'address' => 'House 14, Dhanmondi', 'area' => 'dhaka',
            'note' => '', 'delivery' => '70', 'lowered' => '', 'total' => 207000, 'lines' => [['id' => $saree->id, 'pieces' => 2]]];
        foreach ([1, 2] as $again) {
            $this->post('/s/rongdhonu/orders', $form)->assertSessionHasNoErrors()->assertRedirectContains('/orders/');
        }
        $order = $this->inShop(fn () => Order::query()->sole());
        $this->assertSame([$chat->id, $campaign?->id], [$order->chat_id, $order->campaign_id]);
        $this->assertSame([$order->number], array_column($this->shown("/$chat->id")['chat']['orders'], 'number'));
        $this->get("/s/rongdhonu/orders/$order->id")->assertInertia(fn (Page $page) => $page->where('order.chat', $chat->id));

        // The chat goes, the order stays.
        $this->delete(self::AT."/$chat->id");
        $this->assertNull($this->inShop(fn () => Order::query()->sole()->chat_id));
        $this->get("/s/rongdhonu/orders/$order->id")->assertOk();
    }
}
