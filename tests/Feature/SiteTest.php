<?php

namespace Tests\Feature;

use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\Variant;
use App\Modules\Design\Design;
use App\Modules\Design\Models\OwnPage;
use App\Modules\Shopfront\Actions\SwitchShop;
use App\Modules\Shopfront\Models\LandingPage;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Shop;
use App\Support\Tenancy\Tenant;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Page;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Sites of other kinds than a shop, and the switch for selling. */
final class SiteTest extends TestCase
{
    private const AT = 'http://rongdhonu.poshora.test';

    private Shop $shop;

    private int $person;

    private string $home;

    private int $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->home = url('/s/rongdhonu');
        $person = $this->person();
        $this->person = $person->id;
        $this->shop = $this->shop($person);
        $this->in(function (): void {
            $this->shop->update(['status' => 'live']);
            ShopFront::mine()->update(['delivery_dhaka' => 6000, 'delivery_outside' => 12000, 'headline' => 'Clay and jute']);
            $product = Product::query()->create(['name' => 'Clay cup', 'status' => 'live']);
            Variant::query()->create(['product_id' => $product->id, 'price' => 25000, 'sell_without_stock' => true]);
            LandingPage::query()->create(['product_id' => $product->id, 'slug' => 'cup', 'headline' => 'Cup', 'live' => true]);
            OwnPage::query()->create(['position' => 0, 'address' => 'about', 'title' => 'Who we are', 'text' => 'Potters.', 'foot' => true]);
            $this->product = $product->id;
        });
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

    private function seen(): string
    {
        $seen = '';
        $this->get("$this->home/settings/shop")->assertInertia(function (Page $page) use (&$seen): void {
            $seen = (string) $page->toArray()['props']['site']['seen'];
        });

        return $seen;
    }

    private function set(string $site, bool $sells): void
    {
        $this->post("$this->home/settings/shop/site", ['site' => $site, 'sells' => $sells, 'seen' => $this->seen()])->assertRedirect()->assertSessionHasNoErrors();
    }

    /** @return array<string, array{string, string}> */
    public static function shopAddresses(): array
    {
        return [
            'goods' => ['get', '/products'], 'search' => ['get', '/products?q=cup'], 'one product' => ['get', '/product/PRODUCT'], 'advert page' => ['get', '/offer/cup'],
            'bag' => ['get', '/basket'], 'into the bag' => ['post', '/basket'], 'change the bag' => ['post', '/basket/change'], 'tidy the bag' => ['post', '/basket/tidy'],
            'checkout' => ['get', '/checkout'], 'order' => ['post', '/checkout'], 'keep a number' => ['post', '/checkout/keep'],
        ];
    }

    #[DataProvider('shopAddresses')]
    public function test_nothing_of_the_shop_is_left_when_it_sells_nothing(string $how, string $path): void
    {
        $at = self::AT.str_replace('PRODUCT', (string) $this->product, $path);
        $before = $this->call($how, $at, ['product' => $this->product])->getStatusCode();
        $this->assertLessThan(400, $before);

        $this->set('company', false);
        $this->call($how, $at, ['product' => $this->product])->assertNotFound();

        $this->set('company', true);
        $this->assertSame($before, $this->call($how, $at, ['product' => $this->product])->getStatusCode());
    }

    public function test_the_first_page_has_its_headline_and_its_own_pages_but_no_goods(): void
    {
        foreach (ShopFront::LOOKS as $look) {
            $this->in(fn () => ShopFront::mine()->update(['look' => $look]));
            $this->set('shop', true);
            $this->get(self::AT)->assertOk()->assertSee('Clay cup')->assertSee('href="/basket"', false);

            $this->set('company', false);
            $this->get(self::AT)->assertOk()->assertSee('Clay and jute')->assertSee('Who we are')
                ->assertDontSee('Clay cup')->assertDontSee('/products')->assertDontSee('/basket')->assertDontSee('ডেলিভারি');
        }
        $this->get(self::AT.'/sitemap.xml')->assertOk()->assertSee('/page/about')->assertDontSee('/product')->assertDontSee('/offer/');
    }

    public function test_a_shop_for_one_product_begins_with_that_product(): void
    {
        $other = $this->in(function (): int {
            $other = Product::query()->create(['name' => 'Jute mat', 'description' => 'Woven in Tangail.', 'status' => 'live']);
            Variant::query()->create(['product_id' => $other->id, 'price' => 90000, 'sell_without_stock' => true]);
            ShopFront::mine()->update(['intro' => 'Made by hand.']);

            return $other->id;
        });
        $this->set('single', true);
        foreach (ShopFront::LOOKS as $look) {
            $this->in(fn () => ShopFront::mine()->update(['look' => $look]));
            $this->get(self::AT)->assertOk()->assertSeeInOrder(['Clay and jute', 'Jute mat', 'Made by hand.', 'Woven in Tangail.'])->assertSee('name="now"', false)->assertSee('"@type":"Product"', false)->assertDontSee('Clay cup');
        }

        // The one that the owner has chosen for the top goes first. One that is hidden leaves its place to the newest.
        $top = fn (int ...$ids) => $this->in(fn () => ShopFront::mine()->update(['sections' => [['id' => 'main', 'kind' => 'main', 'goods' => ['which' => 'chosen', 'products' => $ids] + Design::NEWEST]]]));
        $top($this->product, $other);
        $this->get(self::AT)->assertOk()->assertSee('value="'.$this->product.'"', false)->assertDontSee('Jute mat');
        $top($this->product);
        $this->in(fn () => Product::query()->whereKey($this->product)->update(['status' => 'draft']));
        $this->get(self::AT)->assertOk()->assertSee('Jute mat');

        // Without any product it is an ordinary first page, and the order button is gone when nothing is sold.
        $this->in(fn () => Product::query()->update(['status' => 'draft']));
        $this->get(self::AT)->assertOk()->assertSee('Clay and jute')->assertDontSee('name="now"', false);
        $this->in(fn () => Product::query()->update(['status' => 'live']));
        $this->set('single', false);
        $this->get(self::AT)->assertOk()->assertDontSee('name="now"', false)->assertDontSee('Jute mat');
    }

    public function test_a_restaurant_is_not_shown_with_sarees(): void
    {
        $this->in(fn () => Product::query()->update(['status' => 'draft']));
        foreach (['shop' => true, 'single' => true, 'restaurant' => false] as $site => $samples) {
            $this->set($site, true);
            $link = (string) $this->get("$this->home/preview")->headers->get('Location');
            $page = $this->withUnencryptedCookie('preview', explode('pass=', $link)[1])->get(self::AT)->assertOk();
            $samples ? $page->assertSee(__('shopfront.sample.sari')) : $page->assertDontSee(__('shopfront.sample.sari'));
        }
    }

    public function test_such_a_site_opens_without_a_product_or_a_delivery_charge(): void
    {
        $this->in(function (): void {
            Product::query()->update(['status' => 'draft']);
            ShopFront::mine()->update(['delivery_dhaka' => null, 'delivery_outside' => null]);
            $this->shop->update(['status' => 'draft']);
        });
        $this->post("$this->home/open")->assertSessionHasErrors('open');

        $this->set('doctor', false);
        $this->assertTrue($this->in(fn () => app(SwitchShop::class)->open($this->shop)));
        $this->get(self::AT)->assertOk()->assertSee('Clay and jute');

        // While it is open it cannot begin to sell with nothing to send and no charge for it.
        $this->post("$this->home/settings/shop/site", ['site' => 'shop', 'sells' => true, 'seen' => $this->seen()])->assertRedirect()->assertSessionHasErrors('sells');
        $this->assertFalse($this->in(fn () => ShopFront::mine()->sells));
    }

    public function test_it_is_written_down_and_an_old_page_changes_nothing(): void
    {
        $old = $this->seen();
        $this->set('news', false);
        $this->post("$this->home/settings/shop/site", ['site' => 'school', 'sells' => false, 'seen' => $old])->assertRedirect()->assertSessionHasErrors('seen');
        $this->post("$this->home/settings/shop/site", ['site' => 'casino', 'sells' => false, 'seen' => $this->seen()])->assertRedirect()->assertSessionHasErrors('site');
        $this->assertSame('news', $this->in(fn () => ShopFront::mine()->site->value));
        $entry = $this->in(fn () => DB::table('audit_entries')->where('action', 'site.changed')->first());
        $this->assertSame(['site' => 'news', 'sells' => false], json_decode((string) $entry?->after, true));

        $packer = $this->person('+8801712000005', 'Rina');
        $this->seat($this->shop, $packer, Role::Packer);
        $this->actingAs($packer)->post("$this->home/settings/shop/site", ['site' => 'shop', 'sells' => true, 'seen' => 'x'])->assertForbidden();
    }

    public function test_only_the_owner_starts_or_stops_selling(): void
    {
        $manager = $this->person('+8801712000006', 'Shirin');
        $this->seat($this->shop, $manager, Role::Manager);
        $this->actingAs($manager);

        $this->post("$this->home/settings/shop/site", ['site' => 'company', 'sells' => false, 'seen' => $this->seen()])->assertRedirect()->assertSessionHasErrors('sells');
        $this->assertSame(['shop', true], $this->in(fn () => [ShopFront::mine()->site->value, ShopFront::mine()->sells]));
        $this->set('restaurant', true);

        $this->in(fn () => ShopFront::mine()->update(['sells' => false]));
        $this->post("$this->home/settings/shop/site", ['site' => 'restaurant', 'sells' => true, 'seen' => $this->seen()])->assertRedirect()->assertSessionHasErrors('sells');
        $this->assertFalse($this->in(fn () => ShopFront::mine()->sells));
    }
}
