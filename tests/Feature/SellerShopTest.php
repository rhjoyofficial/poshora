<?php

namespace Tests\Feature;

use App\Modules\Accounts\Models\User;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Orders\Models\Coupon;
use App\Modules\Orders\Models\Customer;
use App\Modules\Orders\Models\Order;
use App\Modules\Shopfront\Models\LandingPage;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Shops\Enums\Permission;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use App\Support\Tenancy\Tenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Page;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/** The seller's side of the shop: looks, settings, coupons, advert pages, open and close. */
final class SellerShopTest extends TestCase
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
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private function inShop(callable $work, ?Shop $shop = null): mixed
    {
        return app(Tenant::class)->run($shop ?? $this->mine, $work);
    }

    private function front(): ShopFront
    {
        return $this->inShop(fn () => ShopFront::query()->firstOrFail());
    }

    private function product(string $name = 'Tangail saree', string $status = 'live', ?Shop $shop = null): Product
    {
        $shop ??= $this->mine;
        $seller = $this->inShop(fn () => Member::query()->where('role', Role::Owner)->firstOrFail()->user_id, $shop);
        $this->actingAs(User::query()->whereKey($seller)->firstOrFail())
            ->post("/s/$shop->slug/products", ['name' => $name, 'status' => $status, 'variants' => [['price' => '1850', 'cost' => '1120', 'stock' => '5']]])
            ->assertSessionHasNoErrors();
        $this->actingAs($this->owner);

        return $this->inShop(fn () => Product::query()->latest('id')->firstOrFail(), $shop);
    }

    /** The sign a page got when it was opened, read the way the page reads it. */
    private function sign(string $path, string $prop): string
    {
        $found = '';
        $this->get($path)->assertInertia(function (Page $page) use ($prop, &$found): void {
            $found = (string) data_get($page->toArray()['props'], $prop);
        });
        $this->assertNotSame('', $found);

        return $found;
    }

    /**
     * @param  array<string, mixed>  $change
     * @return TestResponse<Response>
     */
    private function saveSettings(array $change = [], ?string $seen = null): TestResponse
    {
        $off = array_fill_keys(array_map(fn (string $name) => "show_$name", ShopFront::CONTACTS), false);

        return $this->post('/s/rongdhonu/settings', [
            ...$off, 'delivery_dhaka' => '60', 'delivery_outside' => '120', 'keep_unfinished' => true,
            'advance_on' => false, 'advance_under' => '60', 'advance_after' => '3',
            'seen' => $seen ?? $this->sign('/s/rongdhonu/settings', 'values.seen'), ...$change,
        ]);
    }

    /**
     * @param  array<string, mixed>  $change
     * @return array<string, mixed>
     */
    private function coupon(array $change = []): array
    {
        return ['code' => 'EID100', 'kind' => 'taka', 'value' => '100', 'least_total' => '1000', 'active' => true, ...$change];
    }

    // Who may do what

    /** @return array<string, array{Role, list<string>}> */
    public static function roles(): array
    {
        return [
            'manager' => [Role::Manager, ['look', 'settings', 'offers', 'offers/coupon/new', 'offers/page/new']],
            'order staff' => [Role::OrderStaff, []],
            'packer' => [Role::Packer, []],
            'accounts' => [Role::Accounts, []],
        ];
    }

    /** @param list<string> $may */
    #[DataProvider('roles')]
    public function test_each_role_sees_only_its_own_pages(Role $role, array $may): void
    {
        $person = $this->person('+8801712000002', 'Rina');
        $this->seat($this->mine, $person, $role);
        $this->actingAs($person);

        foreach (['look', 'settings', 'offers', 'offers/coupon/new', 'offers/page/new'] as $page) {
            $this->get("/s/rongdhonu/$page")->assertStatus(in_array($page, $may, true) ? 200 : 403);
        }
        foreach (['look', 'look/texts', 'settings', 'offers/coupon', 'offers/page'] as $send) {
            $status = $this->post("/s/rongdhonu/$send")->status();
            $may === [] ? $this->assertSame(403, $status, $send) : $this->assertNotSame(403, $status, $send);
        }
        // Opening and closing is the owner's alone, for a manager too.
        $this->post('/s/rongdhonu/open')->assertForbidden();
        $this->post('/s/rongdhonu/pause')->assertForbidden();
        $this->get('/s/rongdhonu/preview')->assertStatus($may === [] ? 403 : 302);
    }

    public function test_opening_the_shop_can_never_be_given_away(): void
    {
        $this->assertNotContains(Permission::CloseShop, Permission::thatCanBeGiven());
        $this->assertContains(Permission::Settings, Permission::thatCanBeGiven());
    }

    public function test_a_stranger_finds_no_shop_here(): void
    {
        $this->actingAs($this->person('+8801712000003', 'Karim'));

        foreach (['look', 'settings', 'offers', 'preview'] as $page) {
            $this->get("/s/rongdhonu/$page")->assertNotFound();
        }
        $this->post('/s/rongdhonu/open')->assertNotFound();
        $this->post('/s/rongdhonu/settings')->assertNotFound();
    }

    /** A page that names its own data like something every page gets would hide it: labels vanish, or the menu. */
    public function test_no_page_hides_what_every_page_needs(): void
    {
        $product = $this->product();
        $this->post('/s/rongdhonu/orders', [
            'key' => (string) Str::uuid(), 'source' => 'hand', 'name' => 'Labonee', 'phone' => '01819336200', 'address' => 'House 14', 'area' => 'dhaka',
            'delivery' => '70', 'total' => 192000, 'lines' => [['id' => $this->inShop(fn () => $product->variants()->value('id')), 'pieces' => 1]],
        ])->assertSessionHasNoErrors();
        [$order, $buyer] = $this->inShop(fn () => [Order::query()->value('id'), Customer::query()->value('id')]);
        foreach (['', '/look', '/settings', '/offers', '/offers/coupon/new', '/offers/page/new', '/products', '/products/new', "/products/$product->id", '/stock', '/stock/count', '/staff', '/address', '/orders', "/orders/$order", '/orders/new', '/orders/message', '/orders/unfinished', "/orders/$order/change", '/customers', "/customers/$buyer"] as $page) {
            $this->get("/s/rongdhonu$page")->assertOk()->assertInertia(fn (Page $view) => $view
                ->where('texts.save', __('ui.save'))->where('locale', 'bn')->where('shop.slug', 'rongdhonu')->where('seat.role', 'owner')->where('person.name', 'Sabrina'));
        }
    }

    // Looks and the first page

    public function test_the_look_is_changed_and_written_down_once(): void
    {
        $this->post('/s/rongdhonu/look', ['look' => 'orchard'])->assertRedirect()->assertSessionHas('note');
        $this->post('/s/rongdhonu/look', ['look' => 'orchard'])->assertRedirect();
        $this->post('/s/rongdhonu/look', ['look' => '../../secret'])->assertSessionHasErrors('look');
        $this->post('/s/rongdhonu/look', ['look' => ['loom']])->assertSessionHasErrors('look');

        $this->assertSame('orchard', $this->front()->look);
        $this->assertSame(1, $this->inShop(fn () => DB::table('audit_entries')->where('action', 'look.changed')->count()));
    }

    public function test_the_picture_is_kept_replaced_and_taken_away(): void
    {
        $send = fn (array $more) => $this->post('/s/rongdhonu/look/texts', ['headline' => 'Woven in Tangail', 'intro' => 'Sent in two days', 'seen' => $this->sign('/s/rongdhonu/look', 'first_page.seen'), ...$more]);

        $send(['file' => UploadedFile::fake()->image('a.jpg', 900, 600)])->assertSessionHasNoErrors();
        $first = $this->front();
        $this->assertSame(['Woven in Tangail', 900, 600], [$first->headline, $first->picture_width, $first->picture_height]);
        $files = Storage::disk('photos')->allFiles();
        $this->assertNotEmpty($files);

        // Saving only the texts leaves the picture alone.
        $send(['headline' => 'New words'])->assertSessionHasNoErrors();
        $this->assertSame($first->picture, $this->front()->picture);

        $send(['file' => UploadedFile::fake()->image('b.jpg', 800, 800)])->assertSessionHasNoErrors();
        $this->assertNotSame($first->picture, $this->front()->picture);
        $this->assertEmpty(array_intersect($files, Storage::disk('photos')->allFiles()), 'the old picture is still on the disk');

        $send(['drop' => 1])->assertSessionHasNoErrors();
        $this->assertNull($this->front()->picture);
        $this->assertSame([], Storage::disk('photos')->allFiles());
    }

    public function test_a_bad_file_or_an_old_page_leaves_nothing_behind(): void
    {
        $seen = $this->sign('/s/rongdhonu/look', 'first_page.seen');
        $this->post('/s/rongdhonu/look/texts', ['seen' => $seen, 'file' => UploadedFile::fake()->createWithContent('x.jpg', '<?php echo 1;')])->assertSessionHasErrors('file');
        $this->post('/s/rongdhonu/look/texts', ['seen' => $seen, 'headline' => 'First'])->assertSessionHasNoErrors();

        // This page was opened before the headline was saved.
        $this->post('/s/rongdhonu/look/texts', ['seen' => $seen, 'headline' => 'Second', 'file' => UploadedFile::fake()->image('c.jpg', 600, 600)])->assertSessionHasErrors('seen');
        $this->post('/s/rongdhonu/look/texts', ['headline' => 'Third'])->assertSessionHasErrors('seen');
        $this->post('/s/rongdhonu/look/texts', ['headline' => 'Third', 'seen' => ['x']])->assertSessionHasErrors('seen');

        $this->assertSame('First', $this->front()->headline);
        $this->assertSame([], Storage::disk('photos')->allFiles());
    }

    // What buyers see, and delivery

    public function test_settings_are_saved_with_bangla_digits_and_logged_without_the_contacts(): void
    {
        $this->saveSettings(['phone' => '০১৭১২৩৪৫৬৭৮', 'show_phone' => true, 'address' => 'Tangail Sadar', 'delivery_dhaka' => '৬০', 'delivery_outside' => '120.50', 'free_from' => '2,000', 'keep_unfinished' => false])->assertSessionHasNoErrors();

        $front = $this->front();
        $this->assertSame(['+8801712345678', true, false, 6000, 12050, 200000, false], [$front->phone, $front->show_phone, $front->show_address, $front->delivery_dhaka, $front->delivery_outside, $front->free_from, $front->keep_unfinished]);

        $log = $this->inShop(fn () => (string) json_encode(DB::table('audit_entries')->where('action', 'settings.changed')->get()));
        $this->assertStringContainsString('phone', $log);
        $this->assertStringNotContainsString('1712345678', $log);
        $this->assertStringNotContainsString('Tangail Sadar', $log);
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function wrongSettings(): array
    {
        return [
            'one charge only' => [['delivery_outside' => ''], 'delivery_outside'],
            'under zero' => [['delivery_dhaka' => '-5'], 'delivery_dhaka'],
            'over the most' => [['delivery_dhaka' => '10000.01'], 'delivery_dhaka'],
            'too big for the database' => [['delivery_dhaka' => '99999999999999999999'], 'delivery_dhaka'],
            'words' => [['delivery_dhaka' => 'free'], 'delivery_dhaka'],
            'free from nothing' => [['free_from' => '0'], 'free_from'],
            'a wrong phone' => [['phone' => '12345'], 'phone'],
            'a wrong email' => [['email' => 'nobody'], 'email'],
            'nothing to show' => [['show_email' => true], 'email'],
            'a list' => [['address' => ['x']], 'address'],
            'a list as a charge' => [['delivery_dhaka' => ['60']], 'delivery_dhaka'],
            'no answer' => [['keep_unfinished' => 'maybe'], 'keep_unfinished'],
        ];
    }

    /** @param array<string, mixed> $change */
    #[DataProvider('wrongSettings')]
    public function test_a_wrong_setting_is_named_and_nothing_is_saved(array $change, string $field): void
    {
        $this->saveSettings($change)->assertSessionHasErrors($field);
        $this->assertNull($this->front()->delivery_dhaka);
    }

    public function test_a_settings_page_left_open_cannot_undo_newer_work(): void
    {
        $old = $this->sign('/s/rongdhonu/settings', 'values.seen');
        $this->saveSettings()->assertSessionHasNoErrors();
        $this->saveSettings(['delivery_dhaka' => '999'], $old)->assertSessionHasErrors('seen');

        $this->assertSame(6000, $this->front()->delivery_dhaka);
    }

    // Open and close

    public function test_a_shop_opens_only_when_a_buyer_could_order(): void
    {
        $this->post('/s/rongdhonu/open')->assertSessionHasErrors('open');
        $this->product(status: 'draft');
        $this->saveSettings()->assertSessionHasNoErrors();
        $this->post('/s/rongdhonu/open')->assertSessionHasErrors('open');
        $this->assertSame('draft', $this->mine->refresh()->status);

        $this->product('Khadi panjabi');
        $this->get('/s/rongdhonu')->assertInertia(fn (Page $page) => $page->where('ready', ['product' => true, 'delivery' => true]));
        $this->post('/s/rongdhonu/open')->assertSessionHasNoErrors();
        $this->assertSame('live', $this->mine->refresh()->status);

        // While it is open the charge cannot be emptied.
        $this->saveSettings(['delivery_dhaka' => '', 'delivery_outside' => ''])->assertSessionHasErrors('delivery_dhaka');

        $this->post('/s/rongdhonu/pause')->assertRedirect();
        $this->post('/s/rongdhonu/pause')->assertRedirect();
        $this->assertSame('paused', $this->mine->refresh()->status);
        $this->post('/s/rongdhonu/open')->assertSessionHasNoErrors();
        $this->assertSame(['shop.went_live', 'shop.paused', 'shop.went_live'], $this->inShop(fn () => DB::table('audit_entries')->whereIn('action', ['shop.went_live', 'shop.paused'])->orderBy('id')->pluck('action')->all()));
    }

    public function test_a_closed_shop_cannot_be_opened_from_here(): void
    {
        $this->product();
        $this->saveSettings();
        $this->mine->update(['status' => 'closed']);

        $this->post('/s/rongdhonu/open');
        $this->assertSame('closed', $this->mine->refresh()->status);
    }

    // Coupons

    public function test_a_coupon_is_made_and_changed(): void
    {
        $this->post('/s/rongdhonu/offers/coupon', $this->coupon(['code' => ' eid ১০০ ', 'use_limit' => '৫০', 'first_day' => '2026-12-30', 'last_day' => '2026-12-31']))->assertRedirect('/s/rongdhonu/offers');

        $coupon = $this->inShop(fn () => Coupon::query()->sole());
        $this->assertSame(['EID100', 10000, 100000, 50], [$coupon->code, $coupon->value, $coupon->least_total, $coupon->use_limit]);
        // Whole days in Dhaka: from midnight to the midnight after the last day.
        $this->assertSame(['2026-12-29 18:00:00', '2026-12-31 18:00:00'], [$coupon->starts_at?->utc()->toDateTimeString(), $coupon->ends_at?->utc()->toDateTimeString()]);

        $path = "/s/rongdhonu/offers/coupon/$coupon->id";
        $this->get($path)->assertInertia(fn (Page $page) => $page->where('coupon.first_day', '2026-12-30')->where('coupon.last_day', '2026-12-31')->where('coupon.value', '100'));

        $seen = $this->sign($path, 'coupon.seen');
        $this->post($path, $this->coupon(['kind' => 'percent', 'value' => '15%', 'least_total' => '', 'seen' => $seen]))->assertSessionHasNoErrors();
        $this->post($path, $this->coupon(['value' => '900', 'seen' => $seen]))->assertSessionHasErrors('seen');
        $coupon = $this->inShop(fn () => Coupon::query()->sole());
        $this->assertSame(['percent', 15, 0, null], [$coupon->kind, $coupon->value, $coupon->least_total, $coupon->ends_at]);
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function wrongCoupons(): array
    {
        return [
            'short code' => [['code' => 'AB'], 'code'],
            'Bangla code' => [['code' => 'ঈদছাড়'], 'code'],
            'a code with a sign' => [['code' => 'EID-100'], 'code'],
            'a list as code' => [['code' => ['EID']], 'code'],
            'nothing off' => [['value' => '0'], 'value'],
            'under a taka' => [['value' => '0.50'], 'value'],
            'over a hundred percent' => [['kind' => 'percent', 'value' => '101'], 'value'],
            'half a percent' => [['kind' => 'percent', 'value' => '7.5'], 'value'],
            'another kind' => [['kind' => 'gift'], 'kind'],
            'everything free' => [['value' => '500', 'least_total' => '400'], 'least_total'],
            'no uses' => [['use_limit' => '0'], 'use_limit'],
            'too many uses' => [['use_limit' => '99999999999'], 'use_limit'],
            'no such day' => [['last_day' => '2026-02-30'], 'last_day'],
            'turned days' => [['first_day' => '2027-01-05', 'last_day' => '2027-01-04'], 'last_day'],
        ];
    }

    /** @param array<string, mixed> $change */
    #[DataProvider('wrongCoupons')]
    public function test_a_wrong_coupon_is_not_made(array $change, string $field): void
    {
        $this->post('/s/rongdhonu/offers/coupon', $this->coupon($change))->assertSessionHasErrors($field);
        $this->assertSame(0, $this->inShop(fn () => Coupon::query()->count()));
    }

    public function test_a_code_is_used_once_per_shop_and_the_limit_stays_above_the_uses(): void
    {
        $this->post('/s/rongdhonu/offers/coupon', $this->coupon())->assertSessionHasNoErrors();
        $this->post('/s/rongdhonu/offers/coupon', $this->coupon())->assertSessionHasErrors('code');

        $coupon = $this->inShop(function (): Coupon {
            $coupon = Coupon::query()->sole();
            DB::table('coupons')->where('id', $coupon->id)->update(['used' => 7]);

            return $coupon;
        });
        $path = "/s/rongdhonu/offers/coupon/$coupon->id";
        $this->post($path, $this->coupon(['use_limit' => '6', 'seen' => $this->sign($path, 'coupon.seen')]))->assertSessionHasErrors('use_limit');
        $this->post($path, $this->coupon(['use_limit' => '7', 'seen' => $this->sign($path, 'coupon.seen')]))->assertSessionHasNoErrors();
        $this->get('/s/rongdhonu/offers')->assertInertia(fn (Page $page) => $page->where('coupons.0.state', 'used_up')->where('coupons.0.used', 7));
    }

    // Pages for adverts

    public function test_an_advert_page_is_made_changed_and_removed(): void
    {
        $product = $this->product();
        $page = ['product_id' => $product->id, 'headline' => 'Eid saree', 'body' => "Line one\nLine two", 'slug' => 'eid', 'live' => true];

        $this->post('/s/rongdhonu/offers/page', $page)->assertRedirect('/s/rongdhonu/offers');
        $this->post('/s/rongdhonu/offers/page', $page)->assertSessionHasErrors('slug');
        $made = $this->inShop(fn () => LandingPage::query()->sole());
        $this->assertSame("Line one\nLine two", $made->body);

        $path = "/s/rongdhonu/offers/page/$made->id";
        $seen = $this->sign($path, 'page.seen');
        $this->post($path, [...$page, 'live' => false, 'seen' => $seen])->assertSessionHasNoErrors();
        $this->post($path, [...$page, 'seen' => $seen])->assertSessionHasErrors('seen');
        $this->get('/s/rongdhonu/offers')->assertInertia(fn (Page $view) => $view->where('pages.0.state', 'off')->where('pages.0.orders', 0));

        $this->delete($path)->assertRedirect('/s/rongdhonu/offers');
        $this->delete($path)->assertNotFound();
        $this->assertSame(0, $this->inShop(fn () => LandingPage::query()->count()));
    }

    #[DataProvider('wrongSlugs')]
    public function test_a_page_address_is_plain(mixed $slug): void
    {
        $this->post('/s/rongdhonu/offers/page', ['product_id' => $this->product()->id, 'headline' => 'Eid saree', 'slug' => $slug, 'live' => true])->assertSessionHasErrors('slug');
    }

    /** @return array<string, array{mixed}> */
    public static function wrongSlugs(): array
    {
        return ['a way up' => ['../admin'], 'capitals' => ['Eid'], 'a line end' => ["eid\nx"], 'Bangla' => ['ঈদ'], 'a dash at the end' => ['eid-'], 'a list' => [['eid']], 'empty' => ['']];
    }

    public function test_things_of_another_shop_are_out_of_reach(): void
    {
        $other = $this->shop($this->person('+8801712000009', 'Other'), 'other');
        $theirs = $this->product('Secret thing', shop: $other);
        [$coupon, $page] = $this->inShop(fn () => [
            Coupon::query()->create(['code' => 'THEIRS', 'kind' => 'taka', 'value' => 5000, 'least_total' => 0, 'active' => true]),
            LandingPage::query()->create(['product_id' => $theirs->id, 'slug' => 'theirs', 'headline' => 'Theirs', 'live' => true]),
        ], $other);

        $this->get("/s/rongdhonu/offers/coupon/$coupon->id")->assertNotFound();
        $this->post("/s/rongdhonu/offers/coupon/$coupon->id", $this->coupon(['seen' => 'x']))->assertNotFound();
        $this->get("/s/rongdhonu/offers/page/$page->id")->assertNotFound();
        $this->delete("/s/rongdhonu/offers/page/$page->id")->assertNotFound();
        $answer = $this->post('/s/rongdhonu/offers/page', ['product_id' => $theirs->id, 'headline' => 'Mine now', 'slug' => 'eid', 'live' => true]);
        $answer->assertSessionHasErrors('product_id');
        $this->get('/s/rongdhonu/offers/page/new')->assertInertia(fn (Page $view) => $view->where('products', []));
        $this->get('/s/rongdhonu/offers')->assertInertia(fn (Page $view) => $view->where('coupons', [])->where('pages', []));
        $this->assertSame(1, $this->inShop(fn () => LandingPage::query()->count(), $other));
    }

    // See the shop before it opens

    public function test_the_preview_opens_the_chosen_look_and_page_on_this_shop_only(): void
    {
        $product = $this->product();
        $this->inShop(fn () => LandingPage::query()->create(['product_id' => $product->id, 'slug' => 'eid', 'headline' => 'Eid saree', 'live' => true]));

        // All links first: after a visit to the shop, a short address in a test means the shop.
        $link = fn (string $query): string => (string) $this->get("/s/rongdhonu/preview?$query")->assertRedirect()->headers->get('Location');
        $bad = array_map(fn (string $offer) => $link('offer='.rawurlencode($offer)), ['//evil.example', 'https://evil.example', '../x', "eid\r\nX: y"]);
        $bad[] = $link('look[]=x&offer[]=y');
        $to = $link('look=reading&offer=eid');
        $this->assertStringContainsString('rongdhonu.', (string) parse_url($to, PHP_URL_HOST));
        $this->get($to)->assertRedirect('http://'.parse_url($to, PHP_URL_HOST).'/offer/eid');

        foreach ($bad as $link) {
            $this->get($link)->assertRedirect('http://'.parse_url($link, PHP_URL_HOST));
        }
        $this->assertSame('loom', $this->front()->look);
    }
}
