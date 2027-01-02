<?php

namespace Tests\Feature;

use App\Modules\Accounts\Models\User;
use App\Modules\Catalogue\Models\Category;
use App\Modules\Catalogue\Models\Photo;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\Variant;
use App\Modules\Catalogue\PhotoStore;
use App\Modules\Orders\Models\Tag;
use App\Modules\Shops\Enums\Permission;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Shop;
use App\Modules\Stock\Enums\Kind;
use App\Modules\Stock\StockBook;
use App\Support\Tenancy\Tenant;
use App\Support\Words;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Inertia\Testing\AssertableInertia as Page;
use Tests\TestCase;

final class ProductTest extends TestCase
{
    private User $owner;

    private Shop $mine;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('photos');
        $this->owner = $this->person();
        $this->mine = $this->shop($this->owner);
        $this->actingAs($this->owner);
    }

    /**
     * @param  array<string, mixed>  $change
     * @return array<string, mixed>
     */
    private function form(array $change = []): array
    {
        return [
            'name' => 'Tangail saree', 'status' => 'live',
            'variants' => [['price' => '1,850', 'cost' => '1120', 'stock' => '23']],
            // As if the page was opened just now.
            'version' => $this->inShop(fn () => Product::query()->latest('id')->first()?->version),
            ...$change,
        ];
    }

    private function product(): Product
    {
        return $this->inShop(fn () => Product::query()->with('variants.level', 'photos')->latest('id')->firstOrFail());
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

    public function test_a_product_is_added_with_price_cost_and_stock(): void
    {
        $this->post('/s/rongdhonu/products', $this->form([
            'description' => "First line\r\nSecond\tline\n\n\n\nEnd", 'category' => 'Saree',
        ]))->assertRedirect('/s/rongdhonu/products?tab=live');

        $product = $this->product();
        $variant = $product->variants->sole();
        $this->assertSame("First line\nSecond line\n\nEnd", $product->description);
        $this->assertSame(185000, $variant->price);
        $this->assertSame([23, 112000, true], [$variant->level->on_hand, $variant->level->cost(), $variant->level->counted]);
        $this->assertSame(1, $this->inShop(fn () => DB::table('audit_entries')->where('action', 'product.added')->count()));
    }

    public function test_without_a_number_the_stock_is_not_counted(): void
    {
        $this->post('/s/rongdhonu/products', $this->form(['variants' => [['price' => '100', 'cost' => '60']]]))->assertRedirect();

        $level = $this->product()->variants->sole()->level;
        $this->assertSame([0, false, 6000], [$level->on_hand, $level->counted, $level->cost()]);
        $this->get('/s/rongdhonu/products')->assertInertia(fn (Page $page) => $page->where('products.0.state', 'uncounted')->where('counts.out', 0));
    }

    public function test_wrong_numbers_are_refused_at_their_own_field(): void
    {
        $wrong = [
            'price' => [['price' => ''], ['price' => '-1'], ['price' => '1850.555'], ['price' => '1e9'], ['price' => ['5']], ['price' => '99999999999']],
            'offer_price' => [['price' => '100', 'offer_price' => '100'], ['price' => '100', 'offer_price' => '-5']],
            'cost' => [['price' => '100', 'cost' => 'abc']],
            'stock' => [['price' => '100', 'stock' => '-1'], ['price' => '100', 'stock' => '1.5'], ['price' => '100', 'stock' => '1000001']],
        ];

        foreach ($wrong as $field => $rows) {
            foreach ($rows as $row) {
                $this->post('/s/rongdhonu/products', $this->form(['variants' => [$row]]))->assertSessionHasErrors("variants.0.$field");
            }
        }
        $this->assertSame(0, $this->inShop(fn () => Product::query()->count()));
    }

    public function test_sizes_need_names_and_no_two_are_the_same(): void
    {
        $two = fn (string $a, string $b, string $code = '') => $this->form(['option1_name' => 'Size', 'variants' => [
            ['option1' => $a, 'price' => '10', 'sku' => $code], ['option1' => $b, 'price' => '10', 'sku' => strtolower($code)],
        ]]);

        $this->post('/s/rongdhonu/products', $two('40', ''))->assertSessionHasErrors('variants.1.option1');
        $this->post('/s/rongdhonu/products', $two('XL', 'xl'))->assertSessionHasErrors('variants.1.option1');
        $this->post('/s/rongdhonu/products', $two('40', '42', 'AB-1'))->assertSessionHasErrors('variants.1.sku');
        $this->post('/s/rongdhonu/products', $this->form(['variants' => [['price' => '1'], ['price' => '2']]]))->assertSessionHasErrors('variants');
        $this->post('/s/rongdhonu/products', $two('40', '42'))->assertSessionHasNoErrors();
        $this->assertCount(2, $this->product()->variants);
    }

    public function test_two_sizes_can_swap_names_and_a_code_is_taken_once(): void
    {
        $this->post('/s/rongdhonu/products', $this->form(['option1_name' => 'Size', 'variants' => [
            ['option1' => '40', 'price' => '10', 'sku' => 'A'], ['option1' => '42', 'price' => '10', 'sku' => 'B'],
        ]]));
        $product = $this->product();
        [$a, $b] = $product->variants->modelKeys();

        $this->post("/s/rongdhonu/products/$product->id", $this->form(['option1_name' => 'Size', 'variants' => [
            ['id' => $a, 'option1' => '42', 'price' => '10', 'sku' => 'B'], ['id' => $b, 'option1' => '40', 'price' => '10', 'sku' => 'A'],
        ]]))->assertSessionHasNoErrors();
        $this->assertSame('42', $this->inShop(fn () => Variant::query()->findOrFail($a)->option1));

        $this->post('/s/rongdhonu/products', $this->form(['variants' => [['price' => '5', 'sku' => 'b']]]))->assertSessionHasErrors('variants.0.sku');
    }

    public function test_a_size_with_stock_cannot_be_dropped(): void
    {
        $form = fn (array $rows) => $this->form(['option1_name' => 'Size', 'variants' => $rows]);
        $this->post('/s/rongdhonu/products', $form([['option1' => '40', 'price' => '10', 'stock' => '2'], ['option1' => '42', 'price' => '10', 'stock' => '0']]));
        $product = $this->product();
        [$full, $empty] = $product->variants->modelKeys();

        $this->post("/s/rongdhonu/products/$product->id", $form([['id' => $empty, 'option1' => '42', 'price' => '10']]))->assertSessionHasErrors('variants');
        $this->assertCount(2, $this->product()->variants);

        $this->post("/s/rongdhonu/products/$product->id", $form([['id' => $full, 'option1' => '40', 'price' => '10']]))->assertSessionHasNoErrors();
        $this->assertSame([$full], $this->product()->variants->modelKeys());
        // The name is free again.
        $this->post("/s/rongdhonu/products/$product->id", $form([['id' => $full, 'option1' => '40', 'price' => '10'], ['option1' => '42', 'price' => '12']]))->assertSessionHasNoErrors();
        $this->assertCount(2, $this->product()->variants);
    }

    public function test_an_old_page_does_not_bring_back_an_old_cost(): void
    {
        $this->post('/s/rongdhonu/products', $this->form());
        $product = $this->product();
        $id = $product->variants->sole()->id;
        $this->inShop(fn () => app(StockBook::class)->move($id, Kind::Bought, 23, 132000));

        $same = ['id' => $id, 'price' => '1900', 'cost' => '1120', 'cost_was' => 112000];
        $this->post("/s/rongdhonu/products/$product->id", $this->form(['variants' => [$same]]));
        $this->assertSame(122000, $this->product()->variants->sole()->level->cost());

        $this->post("/s/rongdhonu/products/$product->id", $this->form(['variants' => [[...$same, 'cost' => '1150']]]));
        $this->assertSame(115000, $this->product()->variants->sole()->level->cost());
        $log = $this->inShop(fn () => DB::table('audit_entries')->where('action', 'product.price_changed')->sole());
        $this->assertStringContainsString('185000', $log->before);
        $this->assertStringContainsString('190000', $log->after);
    }

    public function test_an_old_page_cannot_undo_what_somebody_else_saved(): void
    {
        $this->post('/s/rongdhonu/products', $this->form(['option1_name' => 'Size', 'variants' => [['option1' => '40', 'price' => '100']]]));
        $product = $this->product();
        $row = ['id' => $product->variants->sole()->id, 'option1' => '40', 'price' => '100'];
        $old = $this->form(['option1_name' => 'Size', 'variants' => [$row], 'description' => 'Soft cotton']);

        $this->post("/s/rongdhonu/products/$product->id", $this->form([
            'option1_name' => 'Size', 'variants' => [[...$row, 'price' => '250'], ['option1' => '42', 'price' => '250']],
            'photos' => ['new0'], 'files' => [$this->photo()],
        ]))->assertSessionHasNoErrors();
        $this->post("/s/rongdhonu/products/$product->id", $old)->assertSessionHasErrors('version');
        $this->post("/s/rongdhonu/products/$product->id", [...$old, 'version' => null])->assertSessionHasErrors('version');

        $now = $this->product();
        $this->assertSame([25000, 25000], $now->variants->pluck('price')->all());
        $this->assertNull($now->description);
        $this->assertCount(1, $now->photos);
        $this->assertCount(count(PhotoStore::SIZES), Storage::disk('photos')->allFiles());
        $this->get("/s/rongdhonu/products/$product->id")->assertInertia(fn (Page $page) => $page->where('product.version', 2));
    }

    public function test_a_new_size_follows_the_owners_choice_to_sell_without_stock(): void
    {
        $sizes = fn (array $rows, array $more = []) => $this->form(['option1_name' => 'Size', 'variants' => $rows, ...$more]);
        $this->post('/s/rongdhonu/products', $sizes([['option1' => '40', 'price' => '100']], ['sell_without_stock' => 1]));
        $product = $this->product();
        $manager = $this->person('+8801712000009', 'Mina');
        $this->seat($this->mine, $manager, Role::Manager);

        $this->actingAs($manager)->post("/s/rongdhonu/products/$product->id", $sizes([['id' => $product->variants->sole()->id, 'option1' => '40', 'price' => '100'], ['option1' => 'Black', 'price' => '100']]))->assertSessionHasNoErrors();
        $this->assertSame([true, true], $this->product()->variants->pluck('sell_without_stock')->all());
    }

    public function test_changes_that_matter_later_are_written_down(): void
    {
        $sizes = fn (array $rows, array $more = []) => $this->form(['option1_name' => 'Size', 'variants' => $rows, ...$more]);
        $this->post('/s/rongdhonu/products', $sizes([['option1' => '40', 'price' => '100']]));
        $product = $this->product();
        $id = $product->variants->sole()->id;
        $this->post("/s/rongdhonu/products/$product->id", $sizes([['id' => $id, 'option1' => '40', 'price' => '100'], ['option1' => '42', 'price' => '120']], ['sell_without_stock' => 1]));
        $this->post("/s/rongdhonu/products/$product->id", $sizes([['id' => $id, 'option1' => '40', 'price' => '100']], ['sell_without_stock' => 1]));
        $this->patch("/s/rongdhonu/stock/$id", ['low_at' => '5']);
        $this->patch("/s/rongdhonu/stock/$id", ['low_at' => '5']);

        $this->assertSame(
            ['product.added', 'product.kind_added', 'product.free_sell_changed', 'product.kind_removed', 'stock.low_changed'],
            $this->inShop(fn () => DB::table('audit_entries')->where('action', 'like', 'product.%')->orWhere('action', 'like', 'stock.%')->orderBy('id')->pluck('action')->all()),
        );
    }

    public function test_one_bangla_letter_typed_in_two_ways_is_the_same(): void
    {
        [$one, $two] = ["\u{09DC}", "\u{09A1}\u{09BC}"];
        $this->post('/s/rongdhonu/products', $this->form(['name' => "শা{$two}ি", 'category' => "শা{$two}ি"]));
        $this->post('/s/rongdhonu/products', $this->form(['name' => 'Another', 'category' => "শা{$one}ি"]));

        $this->assertSame(1, $this->inShop(fn () => Category::query()->count()));
        $this->get('/s/rongdhonu/products?q='.rawurlencode("শা{$one}ি"))->assertInertia(fn (Page $page) => $page->has('products', 1));
        $this->post('/s/rongdhonu/products', $this->form(['option1_name' => 'Size', 'variants' => [['option1' => "ব$one", 'price' => '1'], ['option1' => "ব$two", 'price' => '1']]]))->assertSessionHasErrors('variants.1.option1');
    }

    public function test_an_amount_of_nothing_is_refused_with_its_own_words(): void
    {
        $this->post('/s/rongdhonu/products', $this->form());
        $product = $this->product();
        $id = $product->variants->sole()->id;

        foreach ([['price', ['price' => '0']], ['offer_price', ['offer_price' => '0']], ['cost', ['cost' => '', 'cost_was' => 112000]]] as [$field, $change]) {
            $this->post("/s/rongdhonu/products/$product->id", $this->form(['variants' => [['id' => $id, 'price' => '1850', ...$change]]]))->assertSessionHasErrors("variants.0.$field");
        }
        $this->assertSame(112000, $this->product()->variants->sole()->level->cost());
    }

    public function test_an_english_seller_reads_no_field_names(): void
    {
        $this->owner->forceFill(['locale' => 'en'])->save();
        $this->post('/s/rongdhonu/products', $this->form(['name' => '', 'variants' => [['price' => '']]]))
            ->assertSessionHasErrors(['name' => 'Fill in the name.', 'variants.0.price' => 'Fill in the price.']);
        $this->assertSame(array_keys(require lang_path('bn/validation.php')), array_keys(require lang_path('en/validation.php')));
    }

    public function test_stock_typed_on_an_old_product_changes_nothing(): void
    {
        $this->post('/s/rongdhonu/products', $this->form());
        $product = $this->product();

        $this->post("/s/rongdhonu/products/$product->id", $this->form(['variants' => [['id' => $product->variants->sole()->id, 'price' => '1850', 'stock' => '900']]]));
        $this->assertSame(23, $this->product()->variants->sole()->level->on_hand);
    }

    public function test_without_the_right_the_cost_is_neither_shown_nor_taken(): void
    {
        $this->post('/s/rongdhonu/products', $this->form());
        $product = $this->product();
        $manager = $this->person('+8801712000003', 'Mousumi');
        $seat = $this->seat($this->mine, $manager, Role::Manager);
        $this->inShop(fn () => $seat->adjustments()->create(['permission' => Permission::Costs, 'allowed' => false]));
        $this->actingAs($manager);

        $id = $product->variants->sole()->id;
        foreach (['/products', '/products?tab=no_cost', "/products/$product->id", "/stock/$id", '/stock', '/stock/count'] as $path) {
            $answer = $this->get("/s/rongdhonu$path")->assertOk();
            $this->assertStringNotContainsString('112000', (string) $answer->getContent(), $path);
            $this->assertStringNotContainsString('no_cost', json_encode($answer->viewData('page')['props']['counts'] ?? []) ?: '', $path);
        }

        $this->post("/s/rongdhonu/products/$product->id", $this->form(['sell_without_stock' => true, 'variants' => [['id' => $id, 'price' => '1850', 'cost' => '1']]]))->assertSessionHasNoErrors();
        $variant = $this->product()->variants->sole();
        $this->assertSame(112000, $variant->level->cost());
        $this->assertFalse($variant->sell_without_stock, 'Only the owner may sell what is not there.');
    }

    public function test_a_packer_cannot_open_products_or_stock(): void
    {
        $this->post('/s/rongdhonu/products', $this->form());
        $id = $this->product()->variants->sole()->id;
        $packer = $this->person('+8801712000004', 'Imran');
        $this->seat($this->mine, $packer, Role::Packer);
        $this->actingAs($packer);

        foreach (['/products', '/products/new', '/stock', '/stock/count', "/stock/$id"] as $path) {
            $this->get("/s/rongdhonu$path")->assertForbidden();
        }
        $this->post('/s/rongdhonu/products', $this->form())->assertForbidden();
        $this->post("/s/rongdhonu/stock/$id/count", ['found' => '1', 'seen' => 23, 'why' => 'lost'])->assertForbidden();
        $this->patch("/s/rongdhonu/stock/$id", ['low_at' => '4'])->assertForbidden();
    }

    public function test_photos_are_written_again_in_two_sizes_without_hidden_data(): void
    {
        $file = $this->photo(1600, 900, 'secret-place 23.8,90.4 <?php echo 1;');
        $this->post('/s/rongdhonu/products', $this->form(['photos' => ['new0'], 'files' => [$file]]))->assertSessionHasNoErrors();

        $photo = $this->product()->photos->sole();
        $this->assertSame([1200, 675], [$photo->width, $photo->height]);
        foreach ([1200, 320] as $side) {
            $bytes = (string) Storage::disk('photos')->get("$photo->path-$side.webp");
            $this->assertSame('RIFF', substr($bytes, 0, 4));
            $this->assertStringNotContainsString('secret-place', $bytes);
            $this->assertStringNotContainsString('<?php', $bytes);
            $this->assertSame($side, getimagesizefromstring($bytes)[0] ?? 0);
        }
    }

    public function test_a_photo_taken_standing_is_stored_standing(): void
    {
        // A lying picture, red on the left and blue on the right, with each mark a phone can give.
        $picture = imagecreatetruecolor(200, 100);
        imagefilledrectangle($picture, 0, 0, 99, 99, 0xFF0000);
        imagefilledrectangle($picture, 100, 0, 199, 99, 0x0000FF);
        ob_start();
        imagejpeg($picture, null, 95);
        $plain = (string) ob_get_clean();

        foreach ([1 => 'left', 2 => 'right', 3 => 'right', 4 => 'left', 5 => 'top', 6 => 'top', 7 => 'bottom', 8 => 'bottom'] as $mark => $red) {
            $exif = "Exif\0\0II*\0".pack('VvvvVvvV', 8, 1, 0x0112, 3, 1, $mark, 0, 0);
            $file = UploadedFile::fake()->createWithContent('p.jpg', substr($plain, 0, 2)."\xFF\xE1".pack('n', strlen($exif) + 2).$exif.substr($plain, 2));
            $this->post('/s/rongdhonu/products', $this->form(['photos' => ['new0'], 'files' => [$file]]))->assertSessionHasNoErrors();

            $photo = $this->product()->photos->sole();
            $this->assertSame($mark < 5 ? [200, 100] : [100, 200], [$photo->width, $photo->height], "mark $mark");
            $stored = imagecreatefromstring((string) Storage::disk('photos')->get("$photo->path-1200.webp"));
            $this->assertNotFalse($stored);
            [$x, $y] = ['left' => [20, 50], 'right' => [180, 50], 'top' => [50, 20], 'bottom' => [50, 180]][$red];
            $this->assertGreaterThan(200, imagecolorat($stored, $x, $y) >> 16 & 0xFF, "mark $mark: red is not $red");
        }
    }

    public function test_photos_can_be_moved_added_and_dropped(): void
    {
        $this->post('/s/rongdhonu/products', $this->form(['photos' => ['new0', 'new1'], 'files' => [$this->photo(), $this->photo()]]));
        $product = $this->product();
        [$first, $second] = $product->photos->modelKeys();
        $row = ['variants' => [['id' => $product->variants->sole()->id, 'price' => '1850']]];

        $this->post("/s/rongdhonu/products/$product->id", $this->form([...$row, 'photos' => ['new0', (string) $second], 'files' => [$this->photo()]]))->assertSessionHasNoErrors();

        $now = $this->product()->photos;
        $this->assertCount(2, $now);
        $this->assertSame($second, $now->last()?->id);
        $this->assertNotContains($first, $now->modelKeys());
        $this->assertCount(2 * count(PhotoStore::SIZES), Storage::disk('photos')->allFiles());
    }

    public function test_a_picture_that_lies_about_its_size_is_not_opened(): void
    {
        $sheet = imagecreate(5200, 5200);
        $this->assertNotFalse($sheet);
        imagecolorallocate($sheet, 20, 90, 60);
        ob_start();
        imagepng($sheet);
        $png = (string) ob_get_clean();
        // A part that nobody knows stands before the real head, and says 10 x 10.
        $part = 'zzZz'.pack('NN', 10, 10)."\x08\x06\x00\x00\x00";
        $liar = substr($png, 0, 8).pack('N', 13).$part.pack('N', crc32($part)).substr($png, 8);
        $this->assertSame([10, 10], array_slice((array) getimagesizefromstring($liar), 0, 2));

        $this->post('/s/rongdhonu/products', $this->form(['photos' => ['new0'], 'files' => [UploadedFile::fake()->createWithContent('a.png', $liar)]]))->assertSessionHasErrors('files');
        $this->assertSame([], Storage::disk('photos')->allFiles());
    }

    public function test_a_jpeg_shows_everybody_the_same_size(): void
    {
        $jpeg = function (int $side): string {
            $sheet = imagecreatetruecolor(max(1, $side), max(1, $side));
            ob_start();
            imagejpeg($sheet, null, 10);

            return (string) ob_get_clean();
        };
        $real = $jpeg(5200);
        $small = "\xFF\xC0\x00\x11\x08\x00\x0a\x00\x0a\x03\x01\x22\x00\x02\x11\x01\x03\x11\x01";
        $liars = [
            // A mark without a length. Whoever reads one there jumps into another part of the file.
            "\xFF\x01".pack('n', 2).$small, "\xFF\xD0".pack('n', 2).$small, "\xFF\x00".pack('n', 2).$small, "\xFF\xF0".pack('n', 2).$small,
            // Two sizes.
            $small,
        ];
        foreach ($liars as $i => $liar) {
            $file = UploadedFile::fake()->createWithContent('a.jpg', substr($real, 0, 2).$liar.substr($real, 2));
            $this->assertFalse(PhotoStore::isPhoto((string) $file->getRealPath()), "liar $i");
        }
        // A picture in steps is read anew for each of them, and a thousand empty ones cost a few bytes each.
        $steps = function (int $many): bool {
            $picture = imagecreatetruecolor(900, 900);
            imageinterlace($picture, true);
            ob_start();
            imagejpeg($picture);
            $bytes = (string) ob_get_clean();
            $file = UploadedFile::fake()->createWithContent('a.jpg', substr($bytes, 0, -2).str_repeat("\xFF\xDA\x00\x08\x01\x01\x00\x01\x01\x00\x00", $many)."\xFF\xD9");

            return PhotoStore::isPhoto((string) $file->getRealPath());
        };
        $this->assertSame([true, false], [$steps(0), $steps(1000)]);
        // The file is there only as long as the variable.
        $giant = UploadedFile::fake()->createWithContent('a.jpg', $real);
        $good = UploadedFile::fake()->createWithContent('a.jpg', $jpeg(900));
        $this->assertSame([false, true], [PhotoStore::isPhoto((string) $giant->getRealPath()), PhotoStore::isPhoto((string) $good->getRealPath())]);
    }

    public function test_one_shop_does_not_take_all_the_places_for_photos(): void
    {
        Sleep::fake(syncWithCarbon: true);
        $shop = app(Tenant::class)->run($this->mine, fn () => $this->mine->id);
        foreach (range(1, PhotoStore::OPEN_OF_ONE) as $i) {
            $this->assertTrue(Cache::lock("photos-open:$shop:$i", 600)->get());
        }
        $send = fn (string $slug) => $this->post("/s/$slug/products", $this->form(['photos' => ['new0'], 'files' => [$this->photo()]]));
        $send('rongdhonu')->assertStatus(503);
        $other = $this->person('+8801712000077', 'Keya');
        $this->shop($other, 'keya');
        $this->actingAs($other);
        $send('keya')->assertSessionHasNoErrors();
    }

    public function test_only_a_few_photos_are_open_at_once_over_all_shops(): void
    {
        Sleep::fake(syncWithCarbon: true);
        $locks = array_map(fn (int $i) => Cache::lock("photos-open$i", 600), range(1, PhotoStore::OPEN_AT_ONCE));
        foreach ($locks as $lock) {
            $this->assertTrue($lock->get());
        }
        $send = fn () => $this->post('/s/rongdhonu/products', $this->form(['photos' => ['new0'], 'files' => [$this->photo()]]));
        // Whoever keeps a helper of the pages busy waits two seconds, and one of the files ten.
        $waits = function (array $server) use ($send): int {
            $from = now()->getTimestamp();
            $this->withServerVariables($server);
            $send()->assertStatus(503);

            return (int) (now()->getTimestamp() - $from);
        };
        $this->assertLessThan(5, $waits([]));
        $this->assertGreaterThan(8, $waits(['POOL' => 'files']));
        $this->assertSame([], Storage::disk('photos')->allFiles());

        $locks[2]->release();
        $send()->assertSessionHasNoErrors();
        // And the place is free again for the next one.
        $this->assertTrue(Cache::lock('photos-open'.'3', 10)->get());
    }

    public function test_things_that_are_not_photos_are_refused_and_nothing_is_left_behind(): void
    {
        $bad = [
            'text' => UploadedFile::fake()->createWithContent('a.jpg', '<?php system($_GET[0]);'),
            'svg' => UploadedFile::fake()->createWithContent('a.png', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'),
            'gif' => UploadedFile::fake()->createWithContent('a.gif', base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7')),
            'giant' => UploadedFile::fake()->createWithContent('a.png', $this->giantHeader()),
            'half sent' => UploadedFile::fake()->createWithContent('a.jpg', substr($this->jpeg(600, 400), 0, (int) (strlen($this->jpeg(600, 400)) * 0.6))),
            'cut' => UploadedFile::fake()->createWithContent('a.jpg', substr($this->jpeg(60, 40), 0, 200)),
        ];

        foreach ($bad as $name => $file) {
            $this->post('/s/rongdhonu/products', $this->form(['photos' => ['new0', 'new1'], 'files' => [$this->photo(), $file]]))->assertSessionHasErrors('files');
            $this->assertSame([], Storage::disk('photos')->allFiles(), $name);
        }
        $many = array_map(fn () => $this->photo(), range(1, 9));
        $this->post('/s/rongdhonu/products', $this->form(['photos' => array_map(fn (int $i) => "new$i", range(0, 8)), 'files' => $many]))->assertSessionHasErrors(['photos', 'files']);
        // A mistake in another field also leaves no file.
        $this->post('/s/rongdhonu/products', $this->form(['option1_name' => 'Size', 'photos' => ['new0'], 'files' => [$this->photo()], 'variants' => [['id' => 999, 'option1' => 'x', 'price' => '1']]]))->assertSessionHasErrors();
        $this->assertSame([], Storage::disk('photos')->allFiles());
        $this->assertSame(0, $this->inShop(fn () => Product::query()->count()));
    }

    public function test_another_shops_rows_cannot_be_reached_through_the_form(): void
    {
        $karim = $this->person('+8801712000002', 'Karim');
        $theirs = $this->shop($karim, 'karim-store');
        $this->actingAs($karim)->post('/s/karim-store/products', $this->form(['name' => 'Their shirt', 'category' => 'Men', 'photos' => ['new0'], 'files' => [$this->photo()]]));
        [$product, $variant, $photo] = app(Tenant::class)->run($theirs, fn () => [Product::query()->sole()->id, Variant::query()->sole()->id, Photo::query()->sole()->id]);

        $this->actingAs($this->owner);
        $this->get("/s/rongdhonu/products/$product")->assertNotFound();
        $this->post("/s/rongdhonu/products/$product", $this->form())->assertNotFound();
        $this->get("/s/rongdhonu/stock/$variant")->assertNotFound();
        $this->get("/s/rongdhonu/stock/count?only=$variant")->assertNotFound();
        $this->post("/s/rongdhonu/stock/$variant/count", ['found' => '0', 'seen' => 23, 'why' => 'lost'])->assertNotFound();
        $this->patch("/s/rongdhonu/stock/$variant", ['low_at' => '4'])->assertNotFound();
        $this->post('/s/rongdhonu/products', $this->form(['variants' => [['id' => $variant, 'price' => '1']]]))->assertSessionHasErrors('variants.0.price');
        $this->post('/s/rongdhonu/products', $this->form(['category' => 'Men', 'photos' => [(string) $photo]]))->assertSessionHasNoErrors();
        $this->assertCount(0, $this->product()->photos);

        app(Tenant::class)->run($theirs, function () use ($photo): void {
            $this->assertSame('Their shirt', Product::query()->sole()->name);
            $this->assertSame(23, Variant::query()->sole()->level->on_hand);
            $this->assertNotNull(Photo::query()->find($photo));
            $this->assertSame(1, Category::query()->count());
        });
        $this->assertCount(count(PhotoStore::SIZES), Storage::disk('photos')->allFiles());
        $this->get('/s/rongdhonu/products?q=shirt')->assertInertia(fn (Page $page) => $page->has('products', 0));
    }

    public function test_a_product_gets_tags_and_loses_them_again(): void
    {
        $this->post('/s/rongdhonu/products', $this->form(['tags' => ['Eid', 'eid', 'Cotton']]))->assertSessionHasNoErrors();
        $product = $this->product();
        $names = fn () => $this->inShop(fn () => $product->tags()->pluck('name')->all());
        $this->assertSame(['Cotton', 'Eid'], $names());
        $this->get('/s/rongdhonu/products?q=cott')->assertInertia(fn (Page $page) => $page->has('products', 1));
        $this->get("/s/rongdhonu/products/$product->id")->assertInertia(fn (Page $page) => $page->where('product.tags', ['Cotton', 'Eid'])->where('tags', ['Cotton', 'Eid']));

        $sizes = $this->inShop(fn () => $product->variants()->get()->map(fn (Variant $v) => ['id' => $v->id, 'price' => '1850'])->all());
        $this->post("/s/rongdhonu/products/$product->id", $this->form(['variants' => $sizes, 'tags' => ['EID']]))->assertSessionHasNoErrors();
        $this->assertSame(['Eid'], $names());
        $this->post("/s/rongdhonu/products/$product->id", $this->form(['variants' => $sizes, 'tags' => array_map(fn (int $n) => "t$n", range(1, 11))]))->assertSessionHasErrors('tags');
        $this->post("/s/rongdhonu/products/$product->id", $this->form(['variants' => $sizes, 'tags' => [str_repeat('x', 31)]]))->assertSessionHasErrors('tags.0');
        $this->assertSame(['Eid'], $names());

        // The words of orders and of products are two lists.
        $this->inShop(function (): void {
            Tag::query()->where('kind', 'product')->where('name', 'Cotton')->delete();
            foreach (range(1, Tag::MOST) as $n) {
                Tag::query()->create(['kind' => 'order', 'name' => "o$n"]);
            }
        });
        $this->post("/s/rongdhonu/products/$product->id", $this->form(['variants' => $sizes, 'tags' => ['Winter']]))->assertSessionHasNoErrors();
        $this->assertSame(['Winter'], $names());
    }

    public function test_buyers_see_a_tag_only_when_it_is_shown_and_promises_nothing(): void
    {
        [$eid, $cure, $gift] = $this->inShop(fn () => [
            Tag::query()->create(['kind' => 'product', 'name' => 'Eid'])->id, Tag::query()->create(['kind' => 'product', 'name' => 'Cures diabetes'])->id,
            Tag::query()->create(['kind' => 'order', 'name' => 'Gift'])->id,
        ]);
        $shown = fn (int $id) => $this->inShop(fn () => Tag::query()->findOrFail($id)->shown);
        $at = '/s/rongdhonu/settings/tags';

        $this->patch("$at/$eid", ['shown' => true])->assertSessionHasNoErrors();
        $this->assertTrue($shown($eid));
        $this->patch("$at/$cure", ['shown' => true])->assertSessionHasErrors('name');
        $this->patch("$at/$gift", ['shown' => true])->assertSessionHasNoErrors();
        $this->assertFalse($shown($cure) || $shown($gift));
        // A shown one cannot become a promise later, and a new name leaves it shown.
        $this->patch("$at/$eid", ['name' => 'Cures cancer'])->assertSessionHasErrors('name');
        $this->patch("$at/$eid", ['name' => 'Eid 2027'])->assertSessionHasNoErrors();
        $this->assertTrue($shown($eid));
        $this->patch("$at/$eid", [])->assertSessionHasErrors('name');
        $this->patch("$at/$eid", ['shown' => false])->assertSessionHasNoErrors();
        $this->assertFalse($shown($eid));
    }

    public function test_the_tabs_and_the_search_find_the_right_products(): void
    {
        $add = fn (string $name, string $stock, string $status = 'live', string $code = '') => $this->post('/s/rongdhonu/products', $this->form(['name' => $name, 'status' => $status, 'variants' => [['price' => '10', 'stock' => $stock, 'sku' => $code]]]))->assertSessionHasNoErrors();
        $add('Plenty', '20', code: 'PL_1');
        $add('Few 100%', '3');
        $few = $this->product()->variants->sole()->id;
        $add('None', '0');
        $add('Hidden', '5', 'draft');
        $this->patch("/s/rongdhonu/stock/$few", ['low_at' => '4'])->assertSessionHasNoErrors();

        $names = fn (string $query) => array_column($this->get("/s/rongdhonu/products?$query")->assertOk()->viewData('page')['props']['products'], 'name');
        $this->assertSame(['None', 'Few 100%', 'Plenty'], $names(''));
        $this->assertSame(['Few 100%'], $names('tab=low'));
        $this->assertSame(['None'], $names('tab=out'));
        $this->assertSame(['Hidden'], $names('tab=draft'));
        $this->assertSame(['Plenty'], $names('q=pl_1'));
        $this->assertSame(['Few 100%'], $names('q=100%25'));
        $this->assertSame([], $names('q=pl%251'));
        $this->assertSame(['None', 'Few 100%', 'Plenty'], $names('tab[]=x&q[]=y'));
        $this->get('/s/rongdhonu/products')->assertInertia(fn (Page $page) => $page
            ->where('counts', ['live' => 3, 'low' => 1, 'out' => 1, 'uncounted' => 0, 'no_cost' => 4, 'draft' => 1]));
    }

    public function test_the_list_asks_the_same_number_of_questions_for_any_length(): void
    {
        $ask = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get('/s/rongdhonu/products')->assertOk();

            return count(DB::getQueryLog());
        };
        $this->post('/s/rongdhonu/products', $this->form());
        $one = $ask();
        foreach (range(1, 6) as $i) {
            $this->post('/s/rongdhonu/products', $this->form(['name' => "Product $i"]));
        }
        $this->assertSame($one, $ask());
    }

    public function test_counting_walks_through_everything_and_asks_why_if_fewer(): void
    {
        $this->post('/s/rongdhonu/products', $this->form(['variants' => [['price' => '10']]]));
        $this->post('/s/rongdhonu/products', $this->form(['name' => 'Second']));
        [$new, $old] = $this->inShop(fn () => Variant::query()->orderBy('id')->pluck('id')->all());

        $this->get('/s/rongdhonu/stock/count')->assertInertia(fn (Page $page) => $page->where('variant.id', $new)->where('place', 1)->where('total', 2)->where('variant.counted', false));
        $this->post("/s/rongdhonu/stock/$new/count", ['found' => '৬', 'seen' => 0])->assertRedirect("/s/rongdhonu/stock/count?after=$new");
        $this->post("/s/rongdhonu/stock/$old/count", ['found' => '22', 'seen' => 23])->assertSessionHasErrors('why');
        $this->post("/s/rongdhonu/stock/$old/count", ['found' => '22', 'seen' => 20, 'why' => 'lost'])->assertSessionHasErrors('found');
        $this->post("/s/rongdhonu/stock/$old/count", ['found' => '22', 'seen' => 23, 'why' => 'damaged'])->assertRedirect("/s/rongdhonu/stock/count?after=$old");
        $this->get("/s/rongdhonu/stock/count?after=$old")->assertRedirect('/s/rongdhonu/stock')->assertSessionHas('note', __('products.count_done'));

        $this->post('/s/rongdhonu/products', $this->form(['name' => 'Third', 'variants' => [['price' => '10']]]));
        $last = $this->product()->variants->sole()->id;
        $this->get("/s/rongdhonu/stock/count?after=$last")->assertSessionHas('note', __('products.count_left', ['count' => 1]));

        $this->get("/s/rongdhonu/stock/$new")->assertInertia(fn (Page $page) => $page->where('moves.0.kind', 'opening')->where('moves.0.left', 6)->where('variant.on_hand', 6));
        $this->get("/s/rongdhonu/stock/$old")->assertInertia(fn (Page $page) => $page->where('moves.0.kind', 'damaged')->where('moves.0.change', -1)->where('moves.0.by', 'Sabrina'));
    }

    public function test_what_needs_a_proof_does_not_go_live_without_one(): void
    {
        $at = '/s/rongdhonu/products';
        $honey = ['name' => 'Black seed honey', 'description' => "Good with bread.\nডায়াবেটিস সারায়। কোনো পার্শ্বপ্রতিক্রিয়া নেই"];
        $words = ['ডায়াবেটিস সারায়', 'কোনো পার্শ্বপ্রতিক্রিয়া নেই'];
        $words = array_map(fn (string $text) => Words::clean($text), $words);

        $this->post($at, $this->form($honey))->assertSessionHasErrors(['claims.0' => $words[0], 'claims.1' => $words[1]]);
        $this->post($at, $this->form([...$honey, 'papers' => [$words[0]]]))->assertSessionHasErrors(['claims.0' => $words[1]]);
        $this->assertSame(0, $this->inShop(fn () => Product::query()->count()));

        // A draft may say anything, and the page asks when it is opened again.
        $this->post($at, $this->form([...$honey, 'status' => 'draft']))->assertSessionHasNoErrors();
        $id = $this->product()->id;
        $this->get("$at/$id")->assertInertia(fn (Page $page) => $page->where('product.claims', $words));

        $again = fn (array $change) => $this->post("$at/$id", $this->form([...$honey, 'variants' => [['id' => (string) $this->product()->variants->sole()->id, 'price' => '900']], ...$change]));
        $again(['papers' => $words])->assertSessionHasNoErrors();
        $this->assertSame(['live', 2], [$this->product()->status, count($this->product()->papers)]);
        $log = $this->inShop(fn () => DB::table('audit_entries')->where('action', 'product.papers')->sole());
        $this->assertSame($words, json_decode((string) $log->after, true)['words']);
        $this->get("$at/$id")->assertInertia(fn (Page $page) => $page->where('product.claims', []));

        // The proof stays with its sentence. Another illness in it is another claim.
        $again(['description' => $honey['description']."\nNew stock."])->assertSessionHasNoErrors();
        $again(['description' => 'ক্যান্সার ও ডায়াবেটিস সারায়'])->assertSessionHasErrors('claims.0');
        $again(['description' => 'Good with bread.'])->assertSessionHasNoErrors();
        $this->assertSame([], $this->product()->papers);
        $again([])->assertSessionHasErrors('claims.0');
        // Also in the name, the category and the kinds.
        $again(['name' => 'Miracle honey', 'description' => ''])->assertSessionHasErrors('claims.0');
        $again(['category' => 'Weight loss', 'description' => ''])->assertSessionHasErrors('claims.0');
        $again(['description' => '', 'option1_name' => 'Kind', 'variants' => [['id' => (string) $this->product()->variants->sole()->id, 'price' => '900', 'option1' => 'Cures cough']]])->assertSessionHasErrors('claims.0');
        // So many that nobody can have papers for them all.
        $many = implode("\n", array_map(fn (int $i) => "$i cures cough", range(1, 201)));
        $again(['description' => $many, 'papers' => ['cures cough']])->assertSessionHasErrors('claims.0');
        // What was proved is kept in full, also when more than fits on the page.
        $ill = ['cough', 'cancer', 'fever', 'asthma', 'ulcer', 'acne', 'eczema', 'piles', 'migraine', 'jaundice'];
        $words = array_map(fn (string $one) => "cures $one", $ill);
        $again(['description' => implode(".\n", $words), 'papers' => $words])->assertSessionHasNoErrors();
        $log = $this->inShop(fn () => DB::table('audit_entries')->where('action', 'product.papers')->latest('id')->first());
        $this->assertSame($words, json_decode((string) $log?->after, true)['words']);
    }

    private function photo(int $width = 60, int $height = 40, string $hidden = ''): UploadedFile
    {
        $bytes = $this->jpeg($width, $height);

        if ($hidden !== '') {
            // A comment block right after the start, where cameras also write.
            $bytes = substr($bytes, 0, 2)."\xFF\xFE".pack('n', strlen($hidden) + 2).$hidden.substr($bytes, 2);
        }

        return UploadedFile::fake()->createWithContent('photo.jpg', $bytes);
    }

    private function jpeg(int $width, int $height): string
    {
        ob_start();
        imagejpeg(imagecreatetruecolor(max(1, $width), max(1, $height)));

        return (string) ob_get_clean();
    }

    /** A few bytes that promise a picture of 50,000 by 50,000. */
    private function giantHeader(): string
    {
        $head = 'IHDR'.pack('NNCCCCC', 50000, 50000, 8, 2, 0, 0, 0);

        return "\x89PNG\r\n\x1a\n".pack('N', 13).$head.pack('N', crc32($head));
    }

    public function test_a_size_keeps_what_it_weighs(): void
    {
        $this->post('/s/rongdhonu/products', $this->form(['variants' => [['price' => '1850', 'stock' => '3', 'grams' => 750]]]))->assertSessionHasNoErrors();
        $kept = $this->product();
        $this->assertSame(750, $kept->variants[0]->grams);
        $this->assertSame(750, $this->get("/s/rongdhonu/products/$kept->id")->inertiaProps('product.variants.0.grams'));

        foreach ([0, -5, 30001, '1.5', 'x'] as $wrong) {
            $this->post("/s/rongdhonu/products/$kept->id", $this->form(['variants' => [['id' => $kept->variants[0]->id, 'price' => '1850', 'grams' => $wrong]]]))->assertSessionHasErrors('variants.0.grams');
        }
        $this->post("/s/rongdhonu/products/$kept->id", $this->form(['variants' => [['id' => $kept->variants[0]->id, 'price' => '1850', 'grams' => null]]]))->assertSessionHasNoErrors();
        $this->assertNull($this->product()->variants[0]->grams);
    }
}
