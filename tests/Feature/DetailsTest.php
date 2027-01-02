<?php

namespace Tests\Feature;

use App\Modules\Catalogue\PhotoStore;
use App\Modules\Design\Drafts;
use App\Modules\Design\LiveDesign;
use App\Modules\Design\Models\Turn;
use App\Modules\Shopfront\Library;
use App\Modules\Shopfront\Links;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Shopfront\Models\ShopPicture;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use App\Support\Tenancy\Tenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Name, logo, other places and the pictures of a shop. */
final class DetailsTest extends TestCase
{
    private const AT = 'http://rongdhonu.poshora.test';

    private Shop $shop;

    private int $person;

    /** In full, because a test stays at the address of the shop after it has been there. */
    private string $home;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('photos');
        $this->home = url('/s');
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
    private function in(callable $work, ?Shop $shop = null): mixed
    {
        app(Tenant::class)->actAs($this->person);

        return app(Tenant::class)->run($shop ?? $this->shop, $work);
    }

    /** A red sign on nothing. */
    private function sign(int $width = 300, int $height = 100): UploadedFile
    {
        $picture = imagecreatetruecolor(max(1, $width), max(1, $height));
        imagesavealpha($picture, true);
        imagealphablending($picture, false);
        imagefill($picture, 0, 0, (int) imagecolorallocatealpha($picture, 0, 0, 0, 127));
        imagefilledrectangle($picture, 20, 20, $width - 21, $height - 21, (int) imagecolorallocate($picture, 200, 30, 30));
        ob_start();
        imagepng($picture);

        return UploadedFile::fake()->createWithContent('logo.png', (string) ob_get_clean());
    }

    /**
     * @param  array<string, mixed>  $more
     * @return array<string, mixed>
     */
    private function typed(array $more = []): array
    {
        $values = $this->get($this->home.'/rongdhonu/settings/shop')->assertOk()->viewData('page')['props']['values'];

        return [...$values, ...$more];
    }

    public function test_name_line_and_places_show_on_the_shop_and_nothing_shows_before(): void
    {
        $this->get(self::AT.'/')->assertOk()->assertDontSee('facebook.com')->assertSee('<link rel="icon" href="data:,">', false);

        $this->post($this->home.'/rongdhonu/settings/shop', $this->typed([
            'name' => 'তাঁতঘর', 'motto' => 'ঢাকার তাঁতের গামছা', 'map' => 'https://maps.app.goo.gl/Ab12Cd34',
            'links' => ['facebook' => 'facebook.com/tantghor', 'instagram' => '', 'whatsapp' => '01712000009'],
        ]))->assertSessionHasNoErrors()->assertRedirect();

        $this->get(self::AT.'/')->assertOk()->assertSee('তাঁতঘর')->assertSee('ঢাকার তাঁতের গামছা')
            ->assertSee('href="https://facebook.com/tantghor"', false)->assertSee('href="https://wa.me/8801712000009"', false)
            ->assertSee('https://maps.app.goo.gl/Ab12Cd34', false)->assertDontSee('instagram');
        $this->assertSame(1, $this->in(fn () => DB::table('audit_entries')->where('action', 'details.changed')->count()));
    }

    public function test_an_old_page_does_not_undo_the_work_of_another(): void
    {
        $old = $this->typed(['name' => 'Old page']);
        $this->post($this->home.'/rongdhonu/settings/shop', $this->typed(['name' => 'New name']))->assertRedirect()->assertSessionHasNoErrors();
        $this->post($this->home.'/rongdhonu/settings/shop', $old)->assertSessionHasErrors('seen');
        $this->assertSame('New name', $this->shop->refresh()->name);
    }

    public function test_a_new_logo_does_not_make_the_open_form_old(): void
    {
        $open = $this->typed(['motto' => 'Handmade']);
        $this->post($this->home.'/rongdhonu/settings/shop/logo', ['file' => $this->sign(), 'alone' => false])->assertRedirect()->assertSessionHasNoErrors();
        $this->post($this->home.'/rongdhonu/settings/shop', $open)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('Handmade', $this->in(fn () => ShopFront::mine()->motto));
    }

    /** @return array<string, array{string, string, string|null}> */
    public static function addresses(): array
    {
        return [
            'plain' => ['facebook', 'facebook.com/shop.bd', 'https://facebook.com/shop.bd'],
            'http becomes safe' => ['facebook', 'http://www.facebook.com/profile.php?id=100', 'https://www.facebook.com/profile.php?id=100'],
            'big letters' => ['instagram', 'HTTPS://Instagram.com/Shop', 'https://instagram.com/Shop'],
            'at sign' => ['youtube', 'https://www.youtube.com/@shop', 'https://www.youtube.com/@shop'],
            'bangla digits' => ['whatsapp', '০১৭১২০০০০০৯', 'https://wa.me/8801712000009'],
            'another site' => ['facebook', 'https://facebook.com.evil.example/shop', null],
            'inside the path' => ['facebook', 'https://evil.example/facebook.com/shop', null],
            'before the sign' => ['facebook', 'https://facebook.com@evil.example/', null],
            'a way behind' => ['facebook', 'https://facebook.com\\@evil.example/x', null],
            'a script' => ['facebook', 'javascript:alert(1)//facebook.com/x', null],
            'a quote' => ['facebook', 'https://facebook.com/x"onclick=1', null],
            'another door' => ['tiktok', 'https://tiktok.com:8443/@shop', null],
            'front page only' => ['tiktok', 'https://www.tiktok.com/', null],
            'place of another' => ['tiktok', 'https://facebook.com/shop', null],
            'map' => ['map', 'https://www.google.com/maps/place/Dhaka/@23.7,90.4,15z', 'https://www.google.com/maps/place/Dhaka/@23.7,90.4,15z'],
            'google but no map' => ['map', 'https://www.google.com/url?q=https://evil.example', null],
            'short link but no map' => ['map', 'https://goo.gl/abc123', null],
            'back out of the maps' => ['map', 'https://www.google.com/maps/../url?q=https://evil.example', null],
            'back out, written out' => ['map', 'https://www.google.com/maps/%2e%2E/url?q=https://evil.example', null],
            'back out, written out twice' => ['map', 'https://www.google.com/maps/%252e%252e/url?q=https://evil.example', null],
            'google on a phone' => ['map', 'https://m.google.com/url?q=https://evil.example', null],
            'the maps host sends on too' => ['map', 'https://maps.google.com/url?q=https://evil.example', null],
            'a name with brackets and an apostrophe' => ['map', "https://www.google.com/maps/place/Joy's+Kabab+(Dhanmondi)/@23.7,90.4,15z", 'https://www.google.com/maps/place/Joy%27s+Kabab+%28Dhanmondi%29/@23.7,90.4,15z'],
            'copied with a photo open' => ['map', 'https://www.google.com/maps/place/Star+Kabab/@23.7461,90.3742,3a,75y,90t/data=!3m8!1e2!6shttps:%2F%2Flh3.googleusercontent.com%2Fp%2FAF1Qip%3Dw203!7i4000?entry=ttu', 'https://www.google.com/maps/place/Star+Kabab/@23.7461,90.3742,3a,75y,90t'],
            'a name as it is read' => ['map', 'https://www.google.com/maps/place/Dr. Rahman’s | Dhaka/@23.7,90.4,15z', 'https://www.google.com/maps/place/Dr.%20Rahman%E2%80%99s%20%7C%20Dhaka/@23.7,90.4,15z'],
            'sent on from data' => ['map', 'https://www.google.com/maps/../url/data=https:%2F%2Fevil.example', null],
            'a long Bangla name' => ['map', 'https://www.google.com/maps/place/'.rawurlencode(str_repeat('ধানমন্ডি', 6)).'/@23.7,90.4,15z?entry=ttu&g_ep='.str_repeat('a', 300), 'https://www.google.com/maps/place/'.rawurlencode(str_repeat('ধানমন্ডি', 6)).'/@23.7,90.4,15z'],
            'Bangla letters as they are' => ['map', 'https://www.google.com/maps/place/ধানমন্ডি/@23.7,90.4,15z', 'https://www.google.com/maps/place/'.rawurlencode('ধানমন্ডি').'/@23.7,90.4,15z'],
            'longer than we keep' => ['map', 'https://www.google.com/maps/place/'.str_repeat('a', 1000), null],
            'google of Bangladesh' => ['map', 'https://www.google.com.bd/maps/place/Dhaka', 'https://www.google.com.bd/maps/place/Dhaka'],
            'google of Bangladesh, no map' => ['map', 'https://www.google.com.bd/url?q=https://evil.example', null],
            'messenger' => ['facebook', 'https://m.me/tantghor', 'https://m.me/tantghor'],
            'a short page address' => ['facebook', 'fb.me/tantghor', 'https://fb.me/tantghor'],
            'a shared video' => ['tiktok', 'https://vt.tiktok.com/ZSabc12/', 'https://vt.tiktok.com/ZSabc12/'],
            'the long form of WhatsApp' => ['whatsapp', 'https://api.whatsapp.com/send?phone=8801712000009&text=Hi', 'https://wa.me/8801712000009'],
            'the long form without a number' => ['whatsapp', 'https://api.whatsapp.com/send?text=Hi', null],
            'maps with a question' => ['map', 'https://maps.google.com/?q=23.7,90.4', 'https://maps.google.com/?q=23.7%2C90.4'],
            'maps with a question on google' => ['map', 'https://www.google.com/maps?q=23.7,90.4', 'https://www.google.com/maps?q=23.7%2C90.4'],
            'a number for a page' => ['facebook', 'https://www.facebook.com/profile.php?id=1000123&mibextid=x', 'https://www.facebook.com/profile.php?id=1000123'],
            'a page to sign in by, with a version' => ['facebook', 'https://www.facebook.com/v19.0/dialog/oauth?client_id=1&redirect_uri=https://evil.example', 'https://www.facebook.com/v19.0/dialog/oauth'],
            'an address in a part that is kept' => ['youtube', 'https://www.youtube.com/watch?v=https://evil.example', 'https://www.youtube.com/watch'],
            'facebook sends on' => ['facebook', 'https://www.facebook.com/l.php?u=https://evil.example', null],
            'facebook sends on, two strokes' => ['facebook', 'https://www.facebook.com//l.php?u=https://evil.example', null],
            'youtube sends on' => ['youtube', 'https://www.youtube.com/redirect?q=https://evil.example', null],
        ];
    }

    #[DataProvider('addresses')]
    public function test_only_real_pages_of_these_places_are_taken(string $place, string $typed, ?string $kept): void
    {
        $this->assertSame($kept, $place === 'map' ? Links::map($typed) : Links::read($place, $typed));
    }

    public function test_a_wrong_address_is_told_at_its_field(): void
    {
        $this->post($this->home.'/rongdhonu/settings/shop', $this->typed(['links' => ['facebook' => 'https://evil.example/x'], 'map' => 'no map']))->assertSessionHasErrors(['links.facebook', 'map']);
        $this->assertSame([], $this->in(fn () => ShopFront::mine()->links));
    }

    public function test_a_logo_keeps_what_is_see_through_and_shows_everywhere(): void
    {
        $this->post($this->home.'/rongdhonu/settings/shop/logo', ['file' => $this->sign(), 'alone' => true])->assertRedirect()->assertSessionHasNoErrors();
        $front = $this->in(fn () => ShopFront::mine());
        $this->assertSame([300, 100, true], [$front->logo_width, $front->logo_height, $front->logo_alone]);

        $kept = imagecreatefromstring((string) Storage::disk('photos')->get("$front->logo-320.webp"));
        $this->assertNotFalse($kept);
        $this->assertSame(127, imagecolorsforindex($kept, (int) imagecolorat($kept, 2, 2))['alpha']);
        $icon = imagecreatefromstring((string) Storage::disk('photos')->get("$front->logo-icon.png"));
        $this->assertNotFalse($icon);
        $this->assertSame([PhotoStore::ICON, PhotoStore::ICON], [imagesx($icon), imagesy($icon)]);

        $page = $this->get(self::AT.'/')->assertOk()->assertSee("$front->logo-icon.png", false)->assertSee("$front->logo-1200.webp", false);
        $this->assertMatchesRegularExpression('/<img [^>]*alt="'.preg_quote($this->shop->name, '/').'"/u', (string) $page->getContent());

        $this->post($this->home.'/rongdhonu/settings/shop/logo/alone', ['alone' => false])->assertRedirect()->assertSessionHasNoErrors();
        $this->get(self::AT.'/')->assertSee('<span class="truncate">', false);

        // It goes from the shop but stays in the library.
        $this->delete($this->home.'/rongdhonu/settings/shop/logo')->assertRedirect()->assertSessionHasNoErrors();
        $this->get(self::AT.'/')->assertDontSee((string) $front->logo, false);
        Storage::disk('photos')->assertExists("$front->logo-320.webp");
    }

    public function test_what_is_no_picture_is_not_taken(): void
    {
        $this->post($this->home.'/rongdhonu/settings/shop/logo', ['file' => UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>1</script></svg>'), 'alone' => false])->assertSessionHasErrors('file');
        $this->assertSame([], Storage::disk('photos')->allFiles());
    }

    public function test_a_used_picture_cannot_be_deleted_and_a_free_one_can(): void
    {
        $this->post($this->home.'/rongdhonu/pictures', ['file' => UploadedFile::fake()->image('a.jpg', 640, 480)])->assertRedirect()->assertSessionHasNoErrors();
        $one = $this->in(fn () => ShopPicture::query()->sole());
        $seen = $this->in(fn () => Turn::withDraft()->id ?? 0);
        $this->post($this->home.'/rongdhonu/look/step', ['seen' => $seen, 'step' => '{"do":"photo"}', 'picture' => $one->id])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(['draft'], $this->in(fn () => Library::used())[$one->path]);
        $this->delete($this->home."/rongdhonu/pictures/$one->id")->assertSessionHasErrors('picture');

        $this->in(fn () => app(LiveDesign::class)->publish((int) Turn::withDraft()?->id, 'Sabrina'));
        $this->assertEqualsCanonicalizing(['now', 'old'], $this->in(fn () => Library::used())[$one->path]);
        $this->get($this->home.'/rongdhonu/pictures')->assertOk();
        $this->delete($this->home."/rongdhonu/pictures/$one->id")->assertSessionHasErrors('picture');
        Storage::disk('photos')->assertExists("$one->path-320.webp");

        $this->post($this->home.'/rongdhonu/pictures', ['file' => UploadedFile::fake()->image('b.jpg', 64, 48)]);
        $free = $this->in(fn () => ShopPicture::query()->orderByDesc('id')->firstOrFail());
        $this->delete($this->home."/rongdhonu/pictures/$free->id")->assertRedirect()->assertSessionHasNoErrors();
        Storage::disk('photos')->assertMissing("$free->path-320.webp");
        $this->assertSame(1, $this->in(fn () => ShopPicture::query()->count()));
    }

    public function test_a_step_that_is_refused_leaves_no_picture_behind(): void
    {
        $this->post($this->home.'/rongdhonu/look/step', ['seen' => 999, 'step' => '{"do":"photo"}', 'file' => UploadedFile::fake()->image('a.jpg', 640, 480)])->assertSessionHasErrors('step');
        $this->assertSame(0, $this->in(fn () => ShopPicture::query()->count()));
        $this->assertSame([], Storage::disk('photos')->allFiles());
    }

    public function test_a_picture_from_the_chat_is_in_the_library_once_it_is_live(): void
    {
        $photo = ['path' => str_repeat('c', 32), 'width' => 800, 'height' => 600];
        $this->in(function () use ($photo): void {
            $turn = app(Drafts::class)->hand(Member::query()->where('user_id', $this->person)->firstOrFail(), ['do' => 'photo'], $photo, 0);
            $this->assertSame(0, ShopPicture::query()->count());
            app(LiveDesign::class)->publish($turn->id, 'Sabrina');
            $this->assertSame([$photo['path']], ShopPicture::query()->pluck('path')->all());
        });
    }

    public function test_pictures_of_another_shop_cannot_be_used_or_deleted(): void
    {
        $other = $this->shop($this->person('+8801712000044', 'Karim'), 'other');
        $theirs = app(Tenant::class)->run($other, fn () => ShopPicture::query()->create(['path' => str_repeat('z', 32), 'width' => 10, 'height' => 10]));
        $this->delete($this->home."/rongdhonu/pictures/$theirs->id")->assertNotFound();
        $this->post($this->home.'/rongdhonu/look/step', ['seen' => 0, 'step' => '{"do":"photo"}', 'picture' => $theirs->id])->assertSessionHasErrors('file');
        $this->assertSame(['pictures' => [], 'more' => false], $this->getJson($this->home.'/rongdhonu/pictures/pick')->assertOk()->json());
        $this->get($this->home."/rongdhonu/pictures/$theirs->id/file")->assertNotFound();
        $this->get($this->home.'/other/pictures')->assertNotFound();
    }

    public function test_every_picture_can_be_picked_and_copied_for_a_logo_or_a_product(): void
    {
        $this->in(fn () => ShopPicture::query()->insert(array_map(fn (int $n) => ['shop_id' => $this->shop->id, 'path' => str_pad((string) $n, 32, 'p'), 'width' => 10, 'height' => 10], range(1, 60))));
        $pick = $this->home.'/rongdhonu/pictures/pick';
        $first = $this->getJson($pick)->assertOk()->assertJsonCount(48, 'pictures')->assertJsonPath('more', true)->json('pictures');
        $rest = $this->getJson("$pick?before=".array_last($first)['id'])->assertOk()->assertJsonCount(12, 'pictures')->assertJsonPath('more', false)->json('pictures');
        $this->assertCount(60, array_unique(array_column([...$first, ...$rest], 'id')));
        $this->getJson("$pick?before[]=1")->assertUnprocessable();
        $this->get($this->home.'/rongdhonu/pictures/'.$first[0]['id'].'/file')->assertNotFound();

        $this->post($this->home.'/rongdhonu/pictures', ['file' => UploadedFile::fake()->image('a.jpg', 640, 480)])->assertSessionHasNoErrors();
        $one = $this->in(fn () => ShopPicture::query()->orderByDesc('id')->firstOrFail());
        $bytes = $this->get($this->home."/rongdhonu/pictures/$one->id/file")->assertOk()->assertHeader('Content-Type', 'image/webp')->streamedContent();
        $this->post($this->home.'/rongdhonu/settings/shop/logo', ['file' => UploadedFile::fake()->createWithContent('picture.webp', $bytes), 'alone' => false])->assertSessionHasNoErrors();
        $this->assertSame([640, false], $this->in(fn () => [ShopFront::mine()->logo_width, ShopFront::mine()->logo === $one->path]));
    }

    public function test_staff_need_the_right_for_it(): void
    {
        $packer = $this->person('+8801712000045', 'Rina');
        $this->seat($this->shop, $packer, Role::Packer);
        $this->actingAs($packer);
        foreach ([$this->home.'/rongdhonu/settings/shop', $this->home.'/rongdhonu/pictures', $this->home.'/rongdhonu/pictures/pick'] as $page) {
            $this->get($page)->assertForbidden();
        }
        $this->post($this->home.'/rongdhonu/settings/shop/logo', ['file' => $this->sign(), 'alone' => false])->assertForbidden();
        $this->delete($this->home.'/rongdhonu/settings/shop/logo')->assertForbidden();
    }
}
