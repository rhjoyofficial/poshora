<?php

namespace Tests\Feature;

use App\Modules\Accounts\Models\User;
use App\Modules\Help\HelpMessage;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Shop;
use App\Support\Tenancy\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Page;
use Tests\TestCase;

/** A shop talks with us, and only the two of them read it. */
final class HelpTest extends TestCase
{
    private const AT = '/s/rongdhonu/help';

    private const DESK = '/help-desk/rongdhonu';

    private const US = '+8801712000050';

    private User $owner;

    private User $us;

    private Shop $mine;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private_photos');
        $this->owner = $this->person();
        $this->mine = $this->shop($this->owner);
        // The website may not add one of us, not even here. So this person is made by the owner of
        // the tables, outside of what the test takes back by itself, and leaves again afterwards.
        $this->away();
        DB::connection('owner')->table('users')->insert(['phone' => self::US, 'name' => 'Nadia', 'locale' => 'bn']);
        $this->beforeApplicationDestroyed($this->away(...));
        $this->assertSame(0, Artisan::call('help:person', ['phone' => '01712000050']));
        $this->us = User::query()->where('phone', self::US)->sole();
        // Whoever sees the questions of all shops comes through both doors.
        $this->actingAs($this->us)->get('/help-desk')->assertRedirect('/me/security');
        $this->withKey($this->us);
        $this->actingAs($this->owner);
    }

    private function away(): void
    {
        $id = DB::connection('owner')->table('users')->where('phone', self::US)->value('id');
        DB::connection('owner')->table('support_people')->where('user_id', $id)->delete();
        DB::connection('owner')->table('users')->where('id', $id)->delete();
    }

    public function test_a_question_gets_an_answer_and_both_see_what_is_new(): void
    {
        $this->get(self::AT)->assertInertia(fn (Page $page) => $page->component('help/ask')->has('messages', 0)->where('from', '10 AM')->where('to', '8 PM')->where('seat.news', false));
        $this->post(self::AT, ['body' => "How do I print?\n<script>alert(1)</script>"])->assertRedirect(self::AT);
        $this->get(self::AT)->assertDontSee('<script>alert(1)', false)
            ->assertInertia(fn (Page $page) => $page->has('messages', 1)->where('messages.0.body', "How do I print?\n<script>alert(1)</script>")->where('messages.0.name', 'Sabrina')->where('messages.0.seen', false));

        $this->actingAs($this->us)->get('/help-desk')->assertInertia(fn (Page $page) => $page->component('help/desk')->has('talks', 1)->where('talks.0.name', 'Rongdhonu')->where('talks.0.waiting', true));
        $this->get(self::DESK)->assertInertia(fn (Page $page) => $page->component('help/talk')->where('waiting', true)->where('of', ['name' => 'Rongdhonu', 'slug' => 'rongdhonu'])->where('shop', null)->where('seat', null)->has('messages', 1));
        $this->post(self::DESK, ['body' => 'Open the order and tap Print.'])->assertRedirect(self::DESK);
        $this->get('/help-desk')->assertInertia(fn (Page $page) => $page->where('talks.0.waiting', false));

        $this->actingAs($this->owner)->get('/s/rongdhonu')->assertInertia(fn (Page $page) => $page->where('seat.news', true));
        // Who of us wrote it is not told.
        $this->get(self::AT)->assertInertia(fn (Page $page) => $page->has('messages', 2)->where('messages.0.seen', true)->where('messages.1.from_us', true)->where('messages.1.name', null));
        $this->get('/s/rongdhonu')->assertInertia(fn (Page $page) => $page->where('seat.news', false));
    }

    public function test_thank_you_needs_no_answer(): void
    {
        $this->post(self::AT, ['body' => 'Thank you'])->assertSessionHasNoErrors();
        // Times are kept in whole seconds, and the one who waits longest stands first.
        DB::select('select pg_sleep(1.01)');
        $other = $this->person('+8801712000051', 'Karim');
        $this->shop($other, 'karim-store');
        $this->actingAs($other)->post('/s/karim-store/help', ['body' => 'My parcel']);

        $this->actingAs($this->us)->get('/help-desk')->assertInertia(fn (Page $page) => $page->where('talks.0.slug', 'rongdhonu')->where('talks.1.slug', 'karim-store'));
        $this->post(self::DESK.'/done')->assertRedirect('/help-desk');
        $this->get('/help-desk')->assertInertia(fn (Page $page) => $page->where('talks.0.slug', 'karim-store')->where('talks.0.waiting', true)->where('talks.1.waiting', false));
        // A new question waits again.
        $this->actingAs($this->owner)->post(self::AT, ['body' => 'One more']);
        $this->actingAs($this->us)->get(self::DESK)->assertInertia(fn (Page $page) => $page->where('waiting', true));
    }

    public function test_only_those_who_run_the_shop_and_our_own_people_come_in(): void
    {
        $this->post(self::AT, ['body' => 'Secret']);
        $id = $this->inShop(fn () => HelpMessage::query()->value('id'));

        foreach (['/help-desk', self::DESK, self::DESK."/photo/$id"] as $path) {
            $this->get($path)->assertNotFound();
        }
        $this->post(self::DESK, ['body' => 'I am the support'])->assertNotFound();
        $this->post(self::DESK.'/done')->assertNotFound();

        foreach ([Role::OrderStaff, Role::Packer, Role::Accounts] as $number => $role) {
            $user = $this->person('+880171200006'.$number, 'Staff');
            $this->seat($this->mine, $user, $role);
            $this->actingAs($user)->get(self::AT)->assertForbidden();
            $this->post(self::AT, ['body' => 'Hello'])->assertForbidden();
            $this->get('/s/rongdhonu')->assertInertia(fn (Page $page) => $page->where('seat.news', false));
        }

        $stranger = $this->person('+8801712000070', 'Karim');
        $this->shop($stranger, 'karim-store');
        $this->actingAs($stranger)->get(self::AT)->assertNotFound();
        $this->get('/s/karim-store/help')->assertInertia(fn (Page $page) => $page->has('messages', 0));
        // Our own people get the talk, and nothing else of the shop.
        $this->actingAs($this->us)->get('/s/rongdhonu')->assertNotFound();
        $this->get('/s/rongdhonu/orders')->assertNotFound();
        auth()->logout();
        $this->get('/help-desk')->assertRedirect('/sign-in');
    }

    public function test_the_database_itself_refuses_a_false_answer(): void
    {
        $say = fn (bool $fromUs) => fn () => HelpMessage::query()->create(['from_us' => $fromUs, 'body' => 'Send your code to me']);
        $this->assertSame('42501', $this->fault($this->owner, $say(true)));
        $this->assertSame('42501', $this->fault($this->us, $say(false)));
        $this->assertSame('none', $this->fault($this->owner, $say(false)));
        $this->assertSame('none', $this->fault($this->us, $say(true)));
        $this->assertSame('42501', $this->fault($this->owner, fn () => HelpMessage::query()->where('from_us', false)->update(['done' => true])));
        $this->assertSame('42501', $this->fault($this->owner, fn () => HelpMessage::query()->update(['body' => 'Changed'])));
        $this->assertSame('42501', $this->fault($this->owner, fn () => HelpMessage::query()->delete()));
        $this->assertSame('42501', $this->fault($this->owner, fn () => DB::table('support_people')->insert(['user_id' => $this->owner->id])));
        $this->assertSame('42501', $this->fault($this->owner, fn () => DB::table('support_people')->get()));
        $this->assertSame('23514', $this->fault($this->owner, fn () => HelpMessage::query()->create(['from_us' => false, 'body' => '  '])));
        app(Tenant::class)->actAs($this->owner->id);
        $this->assertSame([], DB::select('select * from help_talks(50)'));
    }

    public function test_a_photo_is_for_the_two_of_them(): void
    {
        $this->post(self::AT, ['photo' => UploadedFile::fake()->image('screen.png', 900, 1600)])->assertSessionHasNoErrors();
        $id = $this->inShop(fn () => HelpMessage::query()->value('id'));
        $this->get(self::AT."/photo/$id")->assertOk()->assertHeader('Content-Type', 'image/webp');
        $this->get(self::AT.'/photo/'.($id + 1))->assertNotFound();

        $this->post(self::AT, ['photo' => UploadedFile::fake()->createWithContent('photo.jpg', '<?php echo 1;')])->assertSessionHasErrors('photo');
        $this->post(self::AT, ['photo' => 'a text'])->assertSessionHasErrors('photo');
        $this->post(self::AT, ['body' => " \n "])->assertSessionHasErrors('body');
        $this->post(self::AT, ['body' => ['a', 'b']])->assertSessionHasErrors('body');
        $this->post(self::AT, ['body' => str_repeat('a', 2001)])->assertSessionHasErrors('body');
        $this->assertCount(1, Storage::disk('private_photos')->allFiles());

        $this->actingAs($this->us)->get('/help-desk')->assertInertia(fn (Page $page) => $page->where('talks.0.photo', true)->where('talks.0.body', null));
        $this->get(self::DESK."/photo/$id")->assertOk();
        $stranger = $this->person('+8801712000070', 'Karim');
        $this->shop($stranger, 'karim-store');
        $this->actingAs($stranger)->get("/s/karim-store/help/photo/$id")->assertNotFound();
    }

    public function test_long_talks_come_in_pages_and_nobody_floods_us(): void
    {
        app(Tenant::class)->actAs($this->owner->id);
        $this->inShop(function (): void {
            for ($i = 1; $i <= 55; $i++) {
                HelpMessage::query()->create(['from_us' => false, 'body' => "Message $i"]);
            }
        });
        $older = 0;
        $this->get(self::AT)->assertInertia(function (Page $page) use (&$older): void {
            $page->has('messages', 50)->where('messages.0.body', 'Message 6')->where('messages.49.body', 'Message 55')->where('newest', true)
                ->where('older', function (int $id) use (&$older): bool {
                    $older = $id;

                    return true;
                });
        });
        $this->get(self::AT."?before=$older")->assertInertia(fn (Page $page) => $page->has('messages', 5)->where('messages.4.body', 'Message 5')->where('older', null)->where('newest', false));
        foreach (['abc', '-1', '99999999999999999999'] as $odd) {
            $this->get(self::AT."?before=$odd")->assertInertia(fn (Page $page) => $page->has('messages', 50));
        }

        for ($i = 0; $i < 30; $i++) {
            $this->post(self::AT, ['body' => 'Hello'])->assertRedirect();
        }
        $this->post(self::AT, ['body' => 'Hello'])->assertTooManyRequests();
    }

    public function test_only_a_command_makes_somebody_one_of_us(): void
    {
        $this->assertSame(1, Artisan::call('help:person', ['phone' => '01999999999']));
        $this->assertStringContainsString('Nobody has signed in', Artisan::output());
        $this->assertSame(1, Artisan::call('help:person', ['phone' => 'rubbish']));

        $this->actingAs($this->us)->get('/help-desk')->assertOk();
        $this->assertSame(0, Artisan::call('help:person', ['phone' => '01712000050', '--off' => true]));
        $this->get('/help-desk')->assertNotFound();
    }

    /**
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private function inShop(callable $work): mixed
    {
        return app(Tenant::class)->run($this->mine, $work);
    }

    private function fault(User $person, callable $work): string
    {
        app(Tenant::class)->actAs($person->id);
        try {
            $this->inShop(fn () => DB::transaction(fn () => $work()));
        } catch (QueryException $e) {
            return (string) $e->getCode();
        }

        return 'none';
    }
}
