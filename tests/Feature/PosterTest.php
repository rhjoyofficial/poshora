<?php

namespace Tests\Feature;

use App\Modules\Catalogue\Claims;
use App\Modules\Catalogue\Models\Photo;
use App\Modules\Posters\Poster;
use App\Modules\Shopfront\Library;
use App\Modules\Shopfront\Models\ShopPicture;
use App\Modules\Shops\Actions\CreateShop;
use App\Modules\Shops\Enums\Role;
use App\Modules\Writing\Models\Writing;
use App\Modules\Writing\NoWriter;
use App\Modules\Writing\Writer;
use App\Modules\Writing\Written;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Page;
use Tests\PlanCase;

final class PosterTest extends PlanCase
{
    private const HOME = '/s/rongdhonu/pictures/ad';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('photos');
        $this->actingAs($this->owner);
    }

    /** @return array<string, mixed> */
    private function typed(string $line = ''): array
    {
        $this->enter();
        $product = Poster::product($this->saree->product_id) ?? $this->fail('It is not in the shop.');

        return ['product' => $product->id, 'seen' => Poster::facts($product)['seen'], 'line' => $line];
    }

    public function test_name_and_price_are_those_of_the_shop(): void
    {
        $this->saree->update(['offer_price' => 42000]);
        $name = $this->saree->product->name;
        $this->get(self::HOME)->assertInertia(fn (Page $page) => $page->component('shopfront/poster')->where('product', null)->where('newest.0.name', $name)->where('newest.0.price', 42000));
        $this->get(self::HOME.'?product='.$this->saree->product_id)->assertInertia(fn (Page $page) => $page->where('product.name', $name)->where('product.price', 42000)->where('product.was', 50000)->where('product.from', false));
        $this->getJson(self::HOME.'/goods?q='.urlencode(mb_substr($name, 0, 3)))->assertOk()->assertJsonPath('0.name', $name);
        $this->getJson(self::HOME.'/goods?q=zzz')->assertOk()->assertExactJson([]);
    }

    public function test_no_picture_leaves_with_an_old_price_or_for_a_product_that_is_gone(): void
    {
        $typed = $this->typed();
        $this->postJson(self::HOME.'/check', $typed)->assertOk();
        $this->enter();
        $this->saree->update(['price' => 51000]);
        $this->postJson(self::HOME.'/check', $typed)->assertJsonValidationErrors('seen');
        $this->post(self::HOME, [...$typed, 'file' => UploadedFile::fake()->image('ad.jpg', 1080, 1350)])->assertSessionHasErrors('seen');
        $this->postJson(self::HOME.'/check', $typed = $this->typed())->assertOk();
        $this->saree->product->update(['status' => 'draft']);
        $this->postJson(self::HOME.'/check', $typed)->assertJsonValidationErrors('product');
        $this->enter();
        $this->assertSame(0, ShopPicture::query()->count());
    }

    public function test_words_that_must_be_proved_are_held_back_unless_the_seller_has_papers(): void
    {
        $this->postJson(self::HOME.'/check', $this->typed('ডায়াবেটিস ভালো করে'))->assertJsonValidationErrors('line');
        $this->postJson(self::HOME.'/check', $this->typed('ঈদের জন্য সুন্দর শাড়ি'))->assertOk();
        $this->enter();
        $this->saree->product->update(['papers' => array_keys(Claims::in('ডায়াবেটিস ভালো করে'))]);
        $this->postJson(self::HOME.'/check', $this->typed('ডায়াবেটিস ভালো করে'))->assertOk();
        $this->postJson(self::HOME.'/check', $this->typed(str_repeat('ক', 61)))->assertJsonValidationErrors('line');
    }

    public function test_it_is_kept_in_the_size_it_was_made_for(): void
    {
        $this->post(self::HOME, [...$this->typed('নতুন'), 'file' => UploadedFile::fake()->image('ad.jpg', 1080, 1920)])->assertRedirect()->assertSessionHasNoErrors();
        $this->enter();
        $one = ShopPicture::query()->sole();
        $this->assertSame([1080, 1920], [$one->width, $one->height]);
        $size = getimagesizefromstring((string) Storage::disk('photos')->get("$one->path-1200.webp"));
        $this->assertSame([1080, 1920], is_array($size) ? [$size[0], $size[1]] : null);
        // On a page only its shape counts.
        $this->assertSame([675, 1200], array_values(array_intersect_key(app(Library::class)->choose($one->id) ?? [], ['width' => 0, 'height' => 0])));
        // All others stay as large as before.
        $this->post('/s/rongdhonu/pictures', ['file' => UploadedFile::fake()->image('big.jpg', 1080, 1920)])->assertRedirect();
        $this->enter();
        $this->assertSame(1200, ShopPicture::query()->orderByDesc('id')->firstOrFail()->height);
        $this->post(self::HOME, [...$this->typed(), 'file' => UploadedFile::fake()->create('ad.jpg', 20, 'image/jpeg')])->assertSessionHasErrors('file');
    }

    public function test_photo_and_logo_come_from_our_own_address_and_only_for_this_shop(): void
    {
        $this->post('/s/rongdhonu/pictures', ['file' => UploadedFile::fake()->image('a.jpg', 300, 300)]);
        $this->enter();
        $photo = Photo::query()->create(['product_id' => $this->saree->product_id, 'path' => ShopPicture::query()->sole()->path, 'width' => 300, 'height' => 300, 'position' => 1]);
        $this->get(self::HOME."/photo/$photo->id")->assertOk()->assertHeader('Content-Type', 'image/webp');
        $this->get(self::HOME.'/logo')->assertNotFound();
        $other = $this->person('+8801712000007', 'Other');
        $theirs = app(CreateShop::class)($other, 'Other', 'other-shop');
        $this->actingAs($other)->get("/s/$theirs->slug/pictures/ad/photo/$photo->id")->assertNotFound();
        $this->postJson("/s/$theirs->slug/pictures/ad/check", $this->typed())->assertJsonValidationErrors('product');
    }

    public function test_only_who_may_design(): void
    {
        $packer = $this->person('+8801712000006', 'Mina');
        $this->seat($this->shop, $packer, Role::Packer);
        $this->actingAs($packer)->get(self::HOME)->assertForbidden();
        $this->postJson(self::HOME.'/lines', ['product' => $this->saree->product_id])->assertForbidden();
    }

    public function test_lines_are_looked_through_and_counted(): void
    {
        $this->app->instance(Writer::class, $this->says([
            ['ডায়াবেটিস ভালো করে', 'শেষ সুযোগ, আজই নিন', 'মাত্র 500 টাকা'],
            ['ঈদে পরার জন্য', 'ঈদে পরার জন্য', "ঘরে বসে\nঅর্ডার করুন", 'চতুর্থ'],
        ]));
        $this->postJson(self::HOME.'/lines', ['product' => $this->saree->product_id])->assertOk()->assertJsonPath('lines', ['ঈদে পরার জন্য', 'ঘরে বসে অর্ডার করুন']);
        $this->enter();
        $this->assertSame(['line', 'done', 20], [($one = Writing::query()->sole())->kind, $one->state, $one->read]);

        $this->app->instance(Writer::class, $this->says([['Hurry up'], 'nonsense']));
        $this->postJson(self::HOME.'/lines', ['product' => $this->saree->product_id])->assertJsonValidationErrors('writer');
        $this->enter();
        $this->assertSame('failed', Writing::query()->orderByDesc('id')->firstOrFail()->state);

        $this->app->instance(Writer::class, new NoWriter);
        $this->get(self::HOME.'?product='.$this->saree->product_id)->assertInertia(fn (Page $page) => $page->where('writer', null));
        $this->postJson(self::HOME.'/lines', ['product' => $this->saree->product_id])->assertJsonValidationErrors('writer');
    }

    /** @param list<mixed> $answers */
    private function says(array $answers): Writer
    {
        $writer = $this->createStub(Writer::class);
        $writer->method('isThere')->willReturn(true);
        $writer->method('lines')->willReturnOnConsecutiveCalls(...array_map(fn (mixed $lines) => new Written(['lines' => $lines], 10, 5), $answers));

        return $writer;
    }
}
