<?php

namespace Tests\Feature;

use App\Modules\Design\Design;
use App\Modules\News\Post;
use App\Modules\Shopfront\Library;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Shopfront\Models\ShopPicture;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Shop;
use App\Support\Tenancy\Tenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Page;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/** A site tells its news. */
final class NewsTest extends TestCase
{
    private const AT = 'http://rongdhonu.poshora.test';

    private const NEW = ['title' => 'Open on Friday too', 'text' => "From this week we cook on Friday.\n\nCome after the prayer.", 'day' => '2027-03-20', 'live' => '1'];

    private Shop $shop;

    private int $person;

    private string $home;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Storage::fake('photos');
        // A Saturday in Dhaka, one in the night. In London it is still Friday.
        Carbon::setTestNow('2027-03-19 19:00:00');
        $this->home = url('/s/rongdhonu/news');
        $person = $this->person();
        $this->person = $person->id;
        $this->shop = $this->shop($person);
        $this->in(fn () => $this->shop->update(['status' => 'live']));
        $this->actingAs($person);
    }

    /**
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private function in(callable $work): mixed
    {
        app(Tenant::class)->actAs($this->person);

        return app(Tenant::class)->run($this->shop, $work);
    }

    /** @param array<string, mixed> $other */
    private function post_(array $other = []): Post
    {
        return $this->in(fn () => Post::query()->create($other + ['title' => 'Open on Friday too', 'text' => 'We cook on Friday.', 'for_day' => '2027-03-20', 'live' => true]));
    }

    /** @return TestResponse<Response> */
    private function look(string $path): TestResponse
    {
        app(Tenant::class)->forget();

        return $this->get(self::AT.$path);
    }

    private function seen(int $id): string
    {
        $seen = '';
        $this->get("$this->home/$id")->assertInertia(function (Page $page) use (&$seen): void {
            $seen = $page->toArray()['props']['post']['seen'];
        });

        return $seen;
    }

    public function test_news_is_written_changed_and_deleted(): void
    {
        $this->post($this->home, self::NEW + ['file' => UploadedFile::fake()->image('a.jpg', 900, 600)])->assertRedirect()->assertSessionHasNoErrors();
        $one = $this->in(fn () => Post::query()->sole());
        $this->assertSame(['Open on Friday too', '2027-03-20', true, 900], [$one->title, $one->for_day, $one->live, $one->photo_width]);
        $this->assertSame(['news'], $this->in(fn () => Library::used((string) $one->photo)[(string) $one->photo] ?? null));
        $this->get($this->home)->assertInertia(fn (Page $page) => $page->component('news/index')->where('rows.0.state', 'live')->where('seat.posts', true));

        $seen = $this->seen($one->id);
        $this->post("$this->home/$one->id", ['title' => 'Closed on Friday', 'live' => '0', 'no_photo' => '1', 'seen' => $seen] + self::NEW)->assertRedirect()->assertSessionHasNoErrors();
        $this->post("$this->home/$one->id", ['title' => 'Too late', 'seen' => $seen] + self::NEW)->assertRedirect()->assertSessionHasErrors('seen');
        $one = $this->in(fn () => Post::query()->sole());
        $this->assertSame(['Closed on Friday', false, null, null], [$one->title, $one->live, $one->photo, $one->photo_width]);

        $this->delete("$this->home/$one->id")->assertRedirect($this->home)->assertSessionHasNoErrors();
        $this->in(function (): void {
            $this->assertSame(0, Post::query()->count());
            $this->assertSame(['post.changed', 'post.deleted', 'post.written'], DB::table('audit_entries')->where('action', 'like', 'post.%')->orderBy('action')->pluck('action')->all());
        });
    }

    public function test_the_paragraphs_stay_and_the_next_save_knows_the_first(): void
    {
        $text = "First.\n\nSecond.\nThird.";
        $this->post($this->home, ['text' => $text] + self::NEW)->assertRedirect()->assertSessionHasNoErrors();
        $one = $this->in(fn () => Post::query()->sole());
        $this->assertSame($text, $one->text);
        $seen = $this->seen($one->id);
        $this->post("$this->home/$one->id", ['text' => 'Shorter.', 'seen' => $seen] + self::NEW)->assertRedirect("$this->home/$one->id")->assertSessionHasNoErrors();
        $this->assertNotSame($seen, $this->seen($one->id));
        $this->post("$this->home/$one->id", ['text' => $text, 'seen' => $this->seen($one->id)] + self::NEW)->assertRedirect()->assertSessionHasNoErrors();
    }

    public function test_a_picture_of_the_library_can_stand_on_it_and_is_then_held(): void
    {
        $picture = $this->in(fn () => app(Library::class)->add(UploadedFile::fake()->image('a.jpg', 640, 480)));
        $id = $this->in(fn () => ShopPicture::query()->value('id'));
        $this->post($this->home, self::NEW + ['picture' => $id])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($picture['path'] ?? null, $this->in(fn () => Post::query()->sole()->photo));
        $this->delete(url("/s/rongdhonu/pictures/$id"))->assertRedirect()->assertSessionHasErrors('picture');
        $this->post($this->home, self::NEW + ['picture' => $id + 999])->assertRedirect()->assertSessionHasErrors('file');
        $this->post($this->home, self::NEW + ['file' => UploadedFile::fake()->create('a.jpg', 10, 'image/jpeg')])->assertRedirect()->assertSessionHasErrors('file');
        // A refused one leaves no picture behind.
        $one = $this->in(fn () => Post::query()->sole());
        $this->post("$this->home/$one->id", self::NEW + ['seen' => 'old', 'file' => UploadedFile::fake()->image('b.jpg', 300, 300)])->assertRedirect()->assertSessionHasErrors('seen');
        $this->assertSame(1, $this->in(fn () => ShopPicture::query()->count()));
    }

    public function test_visitors_read_what_is_live_and_whose_day_has_come(): void
    {
        $now = $this->post_();
        $draft = $this->post_(['title' => 'Not ready', 'live' => false]);
        $later = $this->post_(['title' => 'The Eid offer', 'for_day' => '2027-03-21']);

        $this->look('/')->assertOk()->assertDontSee('Open on Friday too')->assertSee('href="/news"', false);
        $this->look('/news')->assertOk()->assertSee('Open on Friday too')->assertDontSee('Not ready')->assertDontSee('The Eid offer');
        $this->look("/news/$now->id")->assertOk()->assertSee('NewsArticle', false)->assertSee('We cook on Friday.')->assertDontSee('noindex', false);
        $this->look("/news/$draft->id")->assertNotFound();
        $this->look("/news/$later->id")->assertNotFound();
        $this->look('/sitemap.xml')->assertSee("/news/$now->id<", false)->assertSee('/news<', false)->assertDontSee("/news/$draft->id<", false)->assertDontSee("/news/$later->id<", false);

        Carbon::setTestNow('2027-03-20 18:00:01');
        $this->look("/news/$later->id")->assertOk();
    }

    public function test_the_seller_looks_at_a_draft_before_anybody_else(): void
    {
        $draft = $this->post_(['title' => 'Not ready', 'live' => false]);
        $link = (string) $this->get(url("/s/rongdhonu/preview?news=$draft->id"))->headers->get('Location');
        app(Tenant::class)->forget();
        $this->get($link)->assertRedirect("/news/$draft->id");
        $pass = explode('&', explode('pass=', $link)[1])[0];
        $this->withUnencryptedCookie('preview', $pass)->look("/news/$draft->id")->assertOk()->assertSee('Not ready')->assertSee('noindex', false);

        // The pass is for this one only, and who may not write news gets none.
        $other = $this->post_(['title' => 'Another draft', 'live' => false]);
        $this->withUnencryptedCookie('preview', $pass)->look("/news/$other->id")->assertNotFound();
        $link = (string) $this->get(str_replace('/news', '/preview', $this->home))->headers->get('Location');
        $pass = explode('pass=', $link)[1];
        $this->assertStringStartsWith('live.', $pass);
        $this->withUnencryptedCookie('preview', $pass)->look("/news/$draft->id")->assertNotFound();
        $packer = $this->person('+8801712000007', 'Rafiq');
        $this->seat($this->shop, $packer, Role::Packer);
        $this->actingAs($packer)->get(str_replace('/news', "/preview?news=$draft->id", $this->home))->assertForbidden();
    }

    public function test_what_was_typed_is_text_and_never_code(): void
    {
        $one = $this->post_(['title' => '</script><script>alert(1)</script>', 'text' => '<img src=x onerror=alert(2)> "quoted"']);
        foreach (['/news', "/news/$one->id", '/'] as $path) {
            $this->in(fn () => ShopFront::mine()->update(['sections' => [['id' => 'main', 'kind' => 'main', 'goods' => Design::NEWEST], ['id' => 'aaaaaa', 'kind' => 'posts', 'title' => 'What is new']]]));
            $this->look($path)->assertOk()->assertDontSee('<script>alert', false)->assertDontSee('<img src=x', false);
        }
    }

    public function test_the_first_page_shows_the_newest_and_leaves_no_empty_place(): void
    {
        $this->in(fn () => ShopFront::mine()->update(['sections' => [['id' => 'main', 'kind' => 'main', 'goods' => Design::NEWEST], ['id' => 'aaaaaa', 'kind' => 'posts', 'title' => 'What is new']]]));
        $this->look('/')->assertOk()->assertDontSee('What is new')->assertDontSee('"/news"', false);
        $this->look('/news')->assertNotFound();
        foreach (range(1, 6) as $n) {
            $this->post_(['title' => "News $n.", 'for_day' => "2027-03-0$n"]);
        }
        $this->look('/')->assertSee('What is new')->assertSee('News 6.')->assertSee('News 2.')->assertDontSee('News 1.')->assertSee('"/news"', false);
    }

    public function test_long_news_lists_have_pages(): void
    {
        $this->in(fn () => Post::query()->insert(array_map(fn (int $n) => ['shop_id' => $this->shop->id, 'title' => "News $n.", 'text' => 'x', 'for_day' => '2027-03-01', 'live' => true], range(1, 14))));
        $this->look('/news')->assertSee('News 14.')->assertDontSee('News 1.')->assertSee('/news?page=2', false);
        $this->look('/news?page=2')->assertOk()->assertSee('News 1.')->assertDontSee('News 2.');
        $this->look('/news?page=3')->assertNotFound();
    }

    public function test_only_who_may_change_the_looks_writes_news(): void
    {
        $one = $this->post_();
        $packer = $this->person('+8801712000007', 'Rafiq');
        $this->seat($this->shop, $packer, Role::Packer);
        $this->actingAs($packer);
        $this->get($this->home)->assertForbidden();
        $this->post($this->home, self::NEW)->assertForbidden();
        $this->delete("$this->home/$one->id")->assertForbidden();
    }

    public function test_wrong_things_are_refused_with_their_reason(): void
    {
        foreach (['title' => '', 'text' => '', 'day' => '2027-02-30', 'live' => 'maybe'] as $field => $wrong) {
            $this->post($this->home, [$field => $wrong] + self::NEW)->assertRedirect()->assertSessionHasErrors($field);
        }
        $this->post($this->home, ['title' => str_repeat('x', 121)] + self::NEW)->assertRedirect()->assertSessionHasErrors('title');
        $this->assertSame(0, $this->in(fn () => Post::query()->count()));
    }
}
