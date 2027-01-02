<?php

namespace Tests\Feature;

use App\Modules\Catalogue\Models\Category;
use App\Modules\Catalogue\Models\Photo;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\Variant;
use App\Modules\Orders\Models\Coupon;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\Tag;
use App\Modules\Orders\Models\UnfinishedOrder;
use App\Modules\Shopfront\Models\LandingPage;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Shopfront\Preview;
use App\Modules\Shops\Models\Shop;
use App\Modules\Stock\Enums\Kind;
use App\Modules\Stock\StockBook;
use App\Support\Hosts;
use App\Support\Tenancy\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/** What a buyer, and a stranger with bad plans, gets from the pages of a shop. */
final class ShopPagesTest extends TestCase
{
    private const AT = 'http://rongdhonu.poshora.test';

    private Shop $shop;

    private Variant $sari;

    protected function setUp(): void
    {
        parent::setUp();
        $this->shop = $this->shop($this->person());
        $this->inShop(function (): void {
            $this->shop->update(['status' => 'live']);
            ShopFront::mine()->update(['delivery_dhaka' => 7000, 'delivery_outside' => 13000]);
            $this->sari = $this->thing('Blue sari');
        });
    }

    /**
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private function inShop(callable $work, ?Shop $shop = null): mixed
    {
        return app(Tenant::class)->run($shop ?? $this->shop, fn () => $work());
    }

    private function thing(string $name, int $price = 185000, int $pieces = 5, string $status = 'live', ?string $about = null): Variant
    {
        $product = Product::query()->create(['name' => $name, 'status' => $status, 'description' => $about]);
        $variant = Variant::query()->create(['product_id' => $product->id, 'price' => $price]);
        app(StockBook::class)->move($variant->id, Kind::Opening, $pieces);

        return $variant;
    }

    /** @return TestResponse<Response> */
    private function look(string $path): TestResponse
    {
        return $this->get(self::AT.$path);
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return TestResponse<Response>
     */
    private function send(string $path, array $fields): TestResponse
    {
        return $this->post(self::AT.$path, $fields);
    }

    private function carry(string $basket): self
    {
        return $this->withUnencryptedCookie('basket', $basket);
    }

    /**
     * @param  array<string, mixed>  $change
     * @return array<string, mixed>
     */
    private function typed(array $change = []): array
    {
        return $change + [
            'key' => (string) Str::uuid(), 'name' => 'Labonee Akter', 'phone' => '01819-336200', 'address' => 'House 14, Road 3, Dhanmondi',
            'area' => 'dhaka', 'seen_dhaka' => 192000, 'seen_outside' => 198000,
        ];
    }

    public function test_from_the_first_page_to_the_order(): void
    {
        $this->look('/')->assertOk()->assertSee('Blue sari')->assertSee('1,850')->assertHeaderMissing('X-Robots-Tag');
        $this->look('/products?q=blue')->assertOk()->assertSee('Blue sari');
        $this->look("/product/{$this->sari->product_id}")->assertOk()->assertSee('Blue sari');

        $this->send('/basket', ['variant' => $this->sari->id, 'now' => '1'])->assertStatus(303)
            ->assertRedirect(self::AT.'/checkout')->assertPlainCookie('basket', "{$this->sari->id}.1");
        $this->carry("{$this->sari->id}.1");
        $this->look('/checkout')->assertOk()->assertSee('value="192000"', false)->assertSee('value="198000"', false);

        $answer = $this->send('/checkout', $this->typed())->assertStatus(303);
        $order = $this->inShop(fn () => Order::query()->sole());
        $answer->assertRedirect(self::AT."/o/$order->token");
        $this->assertSame([192000, '+8801819336200', 'dhaka'], [$order->total, $order->phone, $order->area]);

        // The link may be passed on, so it tells less than the shop knows.
        $this->look("/o/$order->token")->assertOk()->assertSee('1,920')->assertSee('Labonee')
            ->assertDontSee('Akter')->assertDontSee('336200')->assertDontSee('Dhanmondi')->assertSee('noindex', false);
    }

    public function test_a_wrong_field_keeps_what_was_typed(): void
    {
        $this->carry("{$this->sari->id}.1");
        $this->send('/checkout', $this->typed(['phone' => '0181933', 'area' => '']))->assertStatus(422)
            ->assertSee('House 14, Road 3, Dhanmondi')->assertSee('0181933')
            ->assertSee(__('shopfront.need.phone_short', ['count' => 4], 'bn'))->assertSee(__('shopfront.need.area', [], 'bn'));
        $this->assertSame(0, $this->inShop(fn () => Order::query()->count()));
    }

    public function test_bangla_digits_are_a_good_number(): void
    {
        $this->carry("{$this->sari->id}.1");
        $this->send('/checkout', $this->typed(['phone' => '০১৮১৯৩৩৬২০০']))->assertStatus(303);
    }

    public function test_the_price_comes_from_the_shop_and_not_from_the_page(): void
    {
        $this->carry("{$this->sari->id}.1");
        $this->send('/checkout', $this->typed(['seen_dhaka' => 1, 'price' => 1, 'total' => 1]))->assertStatus(422)
            ->assertSee(__('shopfront.refused.changed', [], 'bn'))->assertSee('value="192000"', false);
        $this->assertSame(0, $this->inShop(fn () => Order::query()->count()));
    }

    public function test_sending_twice_makes_one_order_also_when_the_bag_is_empty_by_then(): void
    {
        $typed = $this->typed();
        $this->carry("{$this->sari->id}.1")->send('/checkout', $typed)->assertStatus(303);
        $token = $this->inShop(fn () => Order::query()->sole()->token);

        $this->carry('')->send('/checkout', $typed)->assertRedirect(self::AT."/o/$token");
        $this->assertSame(1, $this->inShop(fn () => Order::query()->count()));
    }

    #[DataProvider('oddBags')]
    public function test_an_odd_bag_breaks_nothing(string $bag): void
    {
        $this->carry($bag);
        $this->look('/')->assertOk();
        $this->look('/basket')->assertOk();
        $this->look('/checkout')->assertRedirect(self::AT.'/basket');
        $this->send('/checkout', $this->typed())->assertStatus(303)->assertRedirect(self::AT.'/basket');
    }

    /** @return list<array{string}> */
    public static function oddBags(): array
    {
        return [[''], ['x'], ['-1.1'], ['0.1'], ['999999999999999999.1'], ['9999999999999999999999.1'], ['1.-5'], ["1.1' or 1=1"], [str_repeat('5.1-', 4000)], ['<script>.1']];
    }

    public function test_things_of_another_shop_are_not_here(): void
    {
        $other = $this->shop($this->person('+8801712000002', 'Karim'), 'karim-store');
        [$theirs, $token] = $this->inShop(function () use ($other): array {
            $other->update(['status' => 'live']);
            ShopFront::mine()->update(['delivery_dhaka' => 7000, 'delivery_outside' => 13000]);
            LandingPage::query()->create(['product_id' => ($thing = $this->thing('Their pot'))->product_id, 'slug' => 'pot', 'headline' => 'Pot', 'live' => true]);

            return [$thing, bin2hex(random_bytes(16))];
        }, $other);

        $this->look("/product/$theirs->product_id")->assertNotFound();
        $this->look('/offer/pot')->assertNotFound();
        $this->look('/')->assertDontSee('Their pot');
        $this->look('/sitemap.xml')->assertOk()->assertDontSee("/product/$theirs->product_id<", false)->assertSee("/product/{$this->sari->product_id}<", false);
        $this->look("/o/$token")->assertNotFound();
        $this->carry("$theirs->id.1");
        $this->look('/basket')->assertOk()->assertDontSee('Their pot');
        $this->send('/checkout', $this->typed())->assertRedirect(self::AT.'/basket');

        // A real order link works only at the shop where it was made.
        $this->carry("{$this->sari->id}.1")->send('/checkout', $this->typed());
        $mine = $this->inShop(fn () => Order::query()->sole()->token);
        $this->get("http://karim-store.poshora.test/o/$mine")->assertNotFound();
    }

    public function test_the_first_page_begins_with_something_to_buy(): void
    {
        $this->inShop(function (): void {
            $photo = fn (Variant $thing, string $path) => Photo::query()->create(['product_id' => $thing->product_id, 'path' => $path, 'width' => 10, 'height' => 10, 'position' => 0]);
            $photo($this->thing('With photo'), 'aaa');
            $photo($this->thing('Sold out', pieces: 0), 'bbb');
            $this->thing('No photo');
            ShopFront::mine()->update(['look' => 'orchard']);
        });

        $page = $this->look('/')->assertOk()->assertSeeInOrder(['With photo', 'No photo', 'Blue sari', 'Sold out']);
        // The big picture is of the product whose name and price stand below it.
        $this->assertStringContainsString('aaa-', Str::before((string) $page->getContent(), 'With photo'));
        $this->assertStringNotContainsString('bbb-', Str::before((string) $page->getContent(), 'With photo'));
    }

    public function test_the_list_shows_what_can_be_bought_before_what_is_sold_out(): void
    {
        $this->inShop(function (): void {
            $this->thing('Newest but gone', pieces: 0);
            $kept = $this->thing('Newer but all kept', pieces: 2);
            app(StockBook::class)->hold(['order', 71], [$kept->id => 2]);
            $this->thing('Made to order', pieces: 0)->update(['sell_without_stock' => true]);
        });

        $this->look('/products')->assertOk()->assertSeeInOrder(['Made to order', 'Blue sari', 'Newer but all kept', 'Newest but gone']);
    }

    public function test_a_missing_page_leads_back_to_an_open_shop_only(): void
    {
        $this->look('/product/999999')->assertNotFound()->assertSee('href="/"', false);
        $this->inShop(fn () => $this->shop->update(['status' => 'draft']));
        $this->look('/product/999999')->assertNotFound()->assertDontSee('href="/"', false);
        $this->get('http://nobody-here.poshora.localhost/x')->assertNotFound()->assertDontSee('href="/"', false);
    }

    public function test_drafts_and_sold_out_things(): void
    {
        $draft = $this->inShop(fn () => $this->thing('Secret plan', status: 'draft'));
        $out = $this->inShop(fn () => $this->thing('Last one', pieces: 0));

        $this->look("/product/$draft->product_id")->assertNotFound();
        $this->look('/products')->assertDontSee('Secret plan');
        $this->look("/product/$out->product_id")->assertOk()->assertSee(__('shopfront.all_sold_out', [], 'bn'))->assertDontSee('name="now"', false);
    }

    public function test_a_shop_that_is_not_open_shows_nothing(): void
    {
        $token = $this->inShop(function (): string {
            $this->shop->update(['status' => 'paused']);

            return Order::query()->first()->token ?? '';
        });

        $this->assertSame('', $token);
        $this->look('/')->assertOk()->assertDontSee('Blue sari')->assertHeader('X-Robots-Tag', 'noindex');
        foreach (['/products', "/product/{$this->sari->product_id}", '/basket', '/checkout', '/sitemap.xml'] as $path) {
            $this->look($path)->assertNotFound()->assertDontSee('Blue sari');
        }
        $this->look('/robots.txt')->assertOk()->assertSee('Disallow: /')->assertDontSee('Sitemap');
        $this->carry("{$this->sari->id}.1")->send('/checkout', $this->typed())->assertNotFound();
        $this->assertSame(0, $this->inShop(fn () => Order::query()->count()));
    }

    public function test_a_buyer_can_follow_an_order_while_the_shop_is_paused(): void
    {
        $this->carry("{$this->sari->id}.1")->send('/checkout', $this->typed());
        $token = $this->inShop(fn () => Order::query()->sole()->token);
        $this->inShop(fn () => $this->shop->update(['status' => 'paused']));

        $this->look("/o/$token")->assertOk()->assertSee('1,920');
    }

    public function test_the_owners_preview(): void
    {
        $this->inShop(fn () => $this->shop->update(['status' => 'draft']));
        $link = Preview::link($this->shop, 'orchard');
        parse_str((string) parse_url($link, PHP_URL_QUERY), $query);
        $pass = is_string($query['pass']) ? $query['pass'] : '';

        $this->look('/preview?pass='.$pass)->assertRedirect(self::AT)->assertPlainCookie('preview', $pass);
        $this->withUnencryptedCookie('preview', $pass)->look('/')->assertOk()->assertSee('data-look="orchard"', false)->assertSee('Blue sari')->assertSee('noindex', false);
        $this->assertSame('loom', $this->inShop(fn () => ShopFront::mine()->look));

        // It is for looking: no order comes out of it.
        $this->carry("{$this->sari->id}.1")->send('/checkout', $this->typed())->assertStatus(422);
        $this->assertSame(0, $this->inShop(fn () => Order::query()->count()));
        $this->carry('')->send('/checkout', $this->typed())->assertStatus(303)->assertRedirect(self::AT.'/basket');

        $this->travel(61)->minutes();
        $this->look('/products')->assertNotFound();
        $this->look('/preview?pass='.$pass)->assertNotFound();
    }

    public function test_a_preview_pass_cannot_be_made_or_used_elsewhere(): void
    {
        $other = $this->shop($this->person('+8801712000002', 'Karim'), 'karim-store');
        $this->inShop(fn () => $this->shop->update(['status' => 'draft']));
        $real = Str::after(Preview::link($this->shop, 'loom'), 'pass=');
        [$look, $until, $sign] = explode('.', $real);

        foreach ([Str::after(Preview::link($other, 'loom'), 'pass='), "reading.$until.$sign", "$look.".((int) $until + 60).".$sign", "$look.$until.", "$look.$until", '', 'x'] as $pass) {
            $this->look('/preview?pass='.urlencode($pass))->assertNotFound();
            $this->withUnencryptedCookie('preview', $pass)->look('/products')->assertNotFound();
        }
        $this->look('/preview?pass[]=x')->assertNotFound();
    }

    public function test_sample_products_are_for_the_preview_of_an_empty_shop_only(): void
    {
        $this->inShop(fn () => Product::query()->update(['status' => 'draft']));
        $sample = __('shopfront.sample.sari', [], 'bn');

        $this->look('/')->assertOk()->assertDontSee($sample);
        $this->withUnencryptedCookie('preview', Str::after(Preview::link($this->shop, 'loom'), 'pass='))->look('/')->assertSee($sample);
    }

    public function test_typed_text_never_becomes_code(): void
    {
        $bad = '</script><script>alert(1)</script><img src=x onerror=alert(2)>"\'';
        $id = $this->inShop(function () use ($bad): int {
            ShopFront::mine()->update(['headline' => Str::limit($bad, 80, ''), 'intro' => $bad, 'address' => $bad, 'show_address' => true]);
            $thing = $this->thing(Str::limit($bad, 120, ''), about: $bad);
            Photo::query()->create(['product_id' => $thing->product_id, 'path' => 'a/b', 'width' => 10, 'height' => 10, 'position' => 0]);
            LandingPage::query()->create(['product_id' => $thing->product_id, 'slug' => 'bad', 'headline' => Str::limit($bad, 60, ''), 'body' => $bad, 'live' => true]);

            return $thing->id;
        });
        $this->carry("$id.1-{$this->sari->id}.1");
        $product = $this->inShop(fn () => Variant::query()->findOrFail($id)->product_id);

        foreach (['/', '/products?q='.urlencode($bad), "/product/$product", '/offer/bad', '/basket', '/checkout'] as $path) {
            $page = (string) $this->look($path)->assertOk()->getContent();
            $this->assertStringNotContainsStringIgnoringCase('<script>alert', $page, $path);
            $this->assertStringNotContainsStringIgnoringCase('<img src=x', $page, $path);
        }
        $page = (string) $this->send('/checkout', $this->typed(['name' => $bad, 'address' => $bad, 'note' => $bad, 'code' => $bad, 'phone' => $bad]))->getContent();
        $this->assertStringNotContainsStringIgnoringCase('<script>alert', $page);
        $this->assertStringNotContainsStringIgnoringCase('<img src=x', $page);

        // The block for search engines is still whole and says the same name.
        preg_match('#<script type="application/ld\+json">(.*?)</script>#s', (string) $this->look("/product/$product")->getContent(), $found);
        $this->assertSame(Str::limit($bad, 120, ''), json_decode($found[1] ?? '', true)['name'] ?? null);
    }

    public function test_a_page_that_says_no_has_its_rules_too(): void
    {
        foreach (['http://nobody-has-this.poshora.test/', 'http://nobody-has-this.poshora.test/product/1'] as $address) {
            $answer = $this->get($address)->assertNotFound()->assertHeader('X-Content-Type-Options', 'nosniff');
            $this->assertStringContainsString("default-src 'none'", (string) $answer->headers->get('Content-Security-Policy'));
        }
        // On the pages of the seller a script that got in with a name or a note does not run.
        $rules = (string) $this->get(Hosts::url(Hosts::admin(), '/sign-in'))->assertOk()->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("script-src 'self' 'wasm-unsafe-eval';", $rules);
        $this->assertStringNotContainsString('unsafe-inline', $rules);
    }

    public function test_the_browser_is_told_what_is_allowed(): void
    {
        $answer = $this->look('/');
        $rules = (string) $answer->headers->get('Content-Security-Policy');
        foreach (["script-src 'self'", "style-src 'self'", "frame-ancestors 'none'", "form-action 'self'"] as $rule) {
            $this->assertStringContainsString("$rule;", "$rules;");
        }
        $this->assertStringNotContainsString('unsafe', $rules);
        $page = (string) $answer->getContent();
        $this->assertDoesNotMatchRegularExpression('/<[^>]+\s(style|on\w+)=/i', $page);
    }

    public function test_a_form_on_another_site_cannot_order(): void
    {
        $this->carry("{$this->sari->id}.1");
        foreach (['https://evil.example', 'null', 'http://karim-store.poshora.test'] as $from) {
            $this->withHeader('Origin', $from)->send('/checkout', $this->typed())->assertForbidden();
            $this->withHeader('Origin', $from)->send('/basket', ['variant' => $this->sari->id])->assertForbidden();
        }
        $this->withHeader('Origin', self::AT)->send('/checkout', $this->typed())->assertStatus(303);
    }

    public function test_language_goes_back_to_this_shop_only(): void
    {
        $this->send('/language', ['language' => 'en', 'back' => '/products?q=a'])->assertRedirect(self::AT.'/products?q=a')->assertPlainCookie('lang', 'en');
        foreach (['https://evil.example', '//evil.example', '/\\evil.example', "/\tevil", 'javascript:alert(1)', '', ['x']] as $back) {
            $this->send('/language', ['language' => 'en', 'back' => $back])->assertRedirect(self::AT);
        }
        $this->withUnencryptedCookie('lang', 'en')->look('/')->assertSee('<html lang="en"', false);
        $this->withUnencryptedCookie('lang', '../x')->look('/')->assertSee('<html lang="bn"', false);
    }

    public function test_contacts_are_private_until_switched_on(): void
    {
        $this->inShop(fn () => ShopFront::mine()->update([
            'phone' => '+8801911000009', 'email' => 'owner@example.test', 'address' => 'Lane 9, Mirpur', 'hours' => 'Ten to eight', 'licence' => 'TRAD/77',
        ]));
        $this->carry("{$this->sari->id}.1");
        $this->send('/checkout', $this->typed());
        $token = $this->inShop(fn () => Order::query()->sole()->token);

        foreach (['/', '/products', "/product/{$this->sari->product_id}", '/basket', '/checkout', "/o/$token", '/nothing-here'] as $path) {
            $page = $this->look($path);
            foreach (['1911', 'owner@example.test', 'Mirpur', 'Ten to eight', 'TRAD/77', '01712000001', '1712000001', 'Sabrina'] as $private) {
                $page->assertDontSee($private);
            }
        }

        $this->inShop(fn () => ShopFront::mine()->update(['show_phone' => true]));
        $this->look('/')->assertSee('tel:+8801911000009', false)->assertDontSee('owner@example.test');
    }

    public function test_a_landing_page_starts_the_order_and_is_remembered(): void
    {
        $landing = $this->inShop(fn () => LandingPage::query()->create(['product_id' => $this->sari->product_id, 'slug' => 'eid', 'headline' => 'Eid blue', 'live' => false]));
        $this->look('/offer/eid')->assertNotFound();
        $this->inShop(fn () => $landing->update(['live' => true]));
        $this->look('/offer/eid')->assertOk()->assertSee('Eid blue');

        $this->send('/basket', ['variant' => $this->sari->id, 'now' => 1, 'landing' => $landing->id])->assertPlainCookie('from', (string) $landing->id);
        $this->carry("{$this->sari->id}.1")->withUnencryptedCookie('from', (string) $landing->id)->send('/checkout', $this->typed())->assertStatus(303);
        $this->assertSame($landing->id, $this->inShop(fn () => Order::query()->sole()->landing_page_id));

        // A made-up one does not stop an order.
        foreach (['999999', 'x', '99999999999999999999'] as $from) {
            $this->withUnencryptedCookie('from', $from)->send('/checkout', $this->typed())->assertStatus(303);
        }
        $this->assertSame(4, $this->inShop(fn () => Order::query()->count()));
    }

    public function test_an_unfinished_order_is_kept_only_when_the_buyer_was_told(): void
    {
        $notice = __('shopfront.keep_notice', [], 'bn');
        $typed = $this->typed(['name' => 'Labonee']);
        $this->carry("{$this->sari->id}.2");

        $this->look('/checkout')->assertSee($notice);
        $this->send('/checkout/keep', $this->typed(['phone' => '0181']))->assertNoContent();
        $this->assertSame(0, $this->inShop(fn () => UnfinishedOrder::query()->count()));
        $this->send('/checkout/keep', $typed)->assertNoContent();
        $this->send('/checkout/keep', $typed)->assertNoContent();
        $kept = $this->inShop(fn () => UnfinishedOrder::query()->sole());
        $this->assertSame(['+8801819336200', [$this->sari->id => 2]], [$kept->phone, $kept->basket]);

        // The order is made, so nothing is unfinished, and a late call does not bring it back.
        $this->send('/checkout', ['seen_dhaka' => 377000] + $typed)->assertStatus(303);
        $this->send('/checkout/keep', $typed)->assertNoContent();
        $this->assertSame(0, $this->inShop(fn () => UnfinishedOrder::query()->count()));

        $this->inShop(fn () => ShopFront::mine()->update(['keep_unfinished' => false]));
        $this->look('/checkout')->assertDontSee($notice);
        $this->send('/checkout/keep', $this->typed())->assertNoContent();
        $this->assertSame(0, $this->inShop(fn () => UnfinishedOrder::query()->count()));
    }

    public function test_nobody_can_fill_the_list_of_unfinished_orders(): void
    {
        $this->carry("{$this->sari->id}.1");
        foreach (range(1, 65) as $_) {
            $this->send('/checkout/keep', $this->typed())->assertNoContent();
        }
        $this->assertSame(60, $this->inShop(fn () => UnfinishedOrder::query()->count()));
    }

    public function test_coupon_codes_cannot_be_guessed(): void
    {
        $this->inShop(fn () => Coupon::query()->create(['code' => 'EID10', 'kind' => 'percent', 'value' => 10]));
        $this->carry("{$this->sari->id}.1");
        $try = fn (string $code) => $this->send('/checkout', $this->typed(['do' => 'code', 'code' => $code]))->assertOk();

        $try('eid 10')->assertSee(__('shopfront.coupon.taken', ['sum' => '185'], 'bn'));
        foreach (range(1, 60) as $n) {
            $try("WRONG$n")->assertSee(__('shopfront.coupon.unknown', [], 'bn'));
        }
        $try('EID10')->assertSee(__('shopfront.coupon.wait', [], 'bn'));
        // Other buyers go on.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9']);
        $try('EID10')->assertSee(__('shopfront.coupon.taken', ['sum' => '185'], 'bn'));
    }

    public function test_the_bag_says_what_changed(): void
    {
        $gone = $this->inShop(fn () => $this->thing('Old thing'));
        $this->inShop(fn () => $gone->product->update(['status' => 'draft']));
        $this->carry("$gone->id.1-{$this->sari->id}.9");

        $this->look('/basket')->assertOk()->assertSee(__('shopfront.gone', [], 'bn'))->assertDontSee('Old thing')
            ->assertSee(__('shopfront.only_left', ['count' => 5], 'bn'))->assertDontSee('href="/checkout"', false);
        $this->look('/checkout')->assertRedirect(self::AT.'/basket');
        $this->send('/basket/tidy', [])->assertPlainCookie('basket', "{$this->sari->id}.9");
        $this->send('/basket/change', ['variant' => $this->sari->id, 'do' => 'less'])->assertPlainCookie('basket', "$gone->id.1-{$this->sari->id}.8");
    }

    public function test_pages_do_not_ask_the_database_more_when_there_are_more_products(): void
    {
        $asked = function (string $path): int {
            $count = 0;
            app('db')->listen(function () use (&$count): void {
                $count++;
            });
            $this->look($path)->assertOk();
            $now = $count;

            return $now;
        };
        $asked('/products');
        $few = $asked('/products');
        $this->inShop(function (): void {
            foreach (range(1, 15) as $n) {
                $this->thing("More $n");
            }
        });
        $this->assertLessThanOrEqual($few, $asked('/products'));
    }

    public function test_a_buyer_narrows_the_list_by_offer_new_and_the_tags_that_are_shown(): void
    {
        $this->look('/products')->assertDontSee('only=');
        $tags = $this->inShop(function (): array {
            $this->sari->product()->update(['first_live_at' => now()->subDays(31)]);
            $this->thing('Red shawl')->update(['offer_price' => 150000]);
            $this->thing('Hidden thing', status: 'draft')->update(['offer_price' => 100000]);
            $tags = [];
            foreach (['Eid' => true, 'Secret' => false, 'Empty' => true, 'Draft only' => true] as $name => $shown) {
                $tags[$name] = Tag::query()->create(['kind' => 'product', 'name' => $name, 'shown' => $shown]);
            }
            Product::query()->where('name', 'Blue sari')->firstOrFail()->tags()->attach([$tags['Eid']->id, $tags['Secret']->id]);
            Product::query()->where('name', 'Hidden thing')->firstOrFail()->tags()->attach($tags['Draft only']->id);

            return array_map(fn (Tag $tag) => $tag->id, $tags);
        });

        $this->look('/products')->assertSee('only=offer', false)->assertSee('only=new', false)->assertSee("only={$tags['Eid']}", false)->assertDontSee('Secret')->assertDontSee('Empty')->assertDontSee('Draft only');
        $this->look('/products?only=offer')->assertSee('Red shawl')->assertDontSee('Blue sari')->assertDontSee('Hidden thing')->assertSee('/products?only=offer">', false);
        $this->look('/products?only=new')->assertSee('Red shawl')->assertDontSee('Blue sari');
        $this->look("/products?only={$tags['Eid']}")->assertSee('Blue sari')->assertDontSee('Red shawl');
        // What was chosen and typed goes along to the next choice.
        $this->look('/products?only=offer&q=shawl')->assertSee("only={$tags['Eid']}&amp;q=shawl", false)->assertSee('/products?q=shawl"', false);
        $this->inShop(function (): void {
            foreach (range(10, 45) as $i) {
                $this->sari->product->tags()->attach(Tag::query()->create(['kind' => 'product', 'name' => "A$i", 'shown' => true])->id);
            }
        });
        $this->look("/products?only={$tags['Eid']}")->assertSee('Blue sari')->assertDontSee('Red shawl');
        // One that is not shown is as unknown as any other word.
        foreach ([$tags['Secret'], 'x', '0', '99999999999999999999'] as $odd) {
            $this->look("/products?only=$odd")->assertOk()->assertSee('Blue sari')->assertSee('Red shawl');
        }
        $this->look('/products?only[]=offer')->assertOk();
        $this->look('/product/'.$this->sari->product_id)->assertSee('Eid')->assertDontSee('Secret');
    }

    public function test_a_product_is_new_once(): void
    {
        $this->inShop(function (): void {
            $product = Product::query()->create(['name' => 'Shawl', 'status' => 'draft'])->refresh();
            $this->assertNull($product->first_live_at);
            $product->update(['status' => 'live']);
            $first = $product->refresh()->first_live_at;
            $this->assertNotNull($first);
            $product->update(['status' => 'draft']);
            $product->update(['status' => 'live']);
            $this->assertEquals($first, $product->refresh()->first_live_at);
        });
    }

    #[DataProvider('oddRequests')]
    public function test_odd_requests_do_not_break_a_page(string $method, string $path, int $status): void
    {
        $this->call($method, self::AT.$path)->assertStatus($status);
    }

    /** @return list<array{string, string, int}> */
    public static function oddRequests(): array
    {
        return [
            ['GET', '/products?q[]=a&category[]=1&page[]=2', 200], ['GET', '/products?page=-1', 200], ['GET', '/products?page=99999999999999999999', 200],
            ['GET', '/products?page=9223372036854775807', 200], ['GET', '/products?page=2', 404], ['GET', '/product/01', 404], ['GET', '/products?q=%25%5F%5C', 200], ['GET', '/products?category=99999999999999999999', 200],
            ['GET', '/product/999999999999999999', 404], ['GET', '/product/0', 404], ['GET', '/product/1%00', 404],
            ['POST', '/basket?variant[]=1', 303], ['POST', '/basket?variant=99999999999999999999', 303], ['POST', '/basket/change?variant=1&pieces[]=2', 303],
            ['POST', '/checkout?key[]=1&name[]=x&area[]=dhaka', 303], ['GET', '/o/'.str_repeat('0', 32), 404], ['DELETE', '/basket', 404],
        ];
    }

    public function test_an_order_takes_away_what_the_buyer_left_before(): void
    {
        $this->inShop(fn () => ShopFront::mine()->update(['keep_unfinished' => true]));
        $this->carry("{$this->sari->id}.1");
        $first = $this->typed();
        $this->send('/checkout/keep', $first)->assertNoContent();
        $this->send('/checkout/keep', $this->typed(['phone' => '01712345678']))->assertNoContent();

        // Back to the bag and to a new page, which has a key of its own.
        $second = $this->typed();
        $this->send('/checkout', $second)->assertStatus(303);
        $this->assertSame(['+8801712345678'], $this->inShop(fn () => UnfinishedOrder::query()->pluck('phone')->all()));

        // The note of the same page, arriving late, also when its key is written the other way.
        $this->send('/checkout/keep', ['key' => strtoupper($second['key'])] + $second)->assertNoContent();
        $this->assertSame(1, $this->inShop(fn () => UnfinishedOrder::query()->count()));
    }

    public function test_an_old_page_sent_again_does_not_empty_a_new_bag(): void
    {
        $other = $this->inShop(fn () => $this->thing('Red sari'));
        $typed = $this->typed();
        $this->carry("{$this->sari->id}.1")->send('/checkout', $typed)->assertStatus(303)->assertCookieExpired('basket');
        $this->carry("{$this->sari->id}.1")->send('/checkout', $typed)->assertStatus(303)->assertCookieExpired('basket');
        $this->carry("$other->id.2")->send('/checkout', $typed)->assertStatus(303)->assertCookieMissing('basket');
        $this->assertSame(1, $this->inShop(fn () => Order::query()->count()));
    }

    public function test_a_refused_code_is_explained_beside_its_field(): void
    {
        $this->inShop(fn () => Coupon::query()->create(['code' => 'EID100', 'kind' => 'taka', 'value' => 10000, 'least_total' => 0]));
        $this->carry("{$this->sari->id}.1");
        $this->send('/checkout', $this->typed(['code' => 'NOPE']))->assertStatus(422)
            ->assertSee(__('shopfront.refused.coupon', [], 'bn'));
        $this->assertMatchesRegularExpression('/<input id="code"[^>]*aria-describedby="code-problem"[^>]* autofocus/', (string) $this->send('/checkout', $this->typed(['code' => 'NOPE']))->getContent());

        // Typed and not applied: the page says the code is in, and the next tap orders.
        $this->send('/checkout', $this->typed(['code' => 'eid 100', 'seen_code' => '']))->assertStatus(422)
            ->assertSee(__('shopfront.refused.new_code', [], 'bn'))->assertDontSee(__('shopfront.refused.changed', [], 'bn'))
            ->assertSee('name="seen_code" value="EID100"', false)->assertSee('value="182000"', false);
        $this->send('/checkout', $this->typed(['code' => 'EID100', 'seen_code' => 'EID100', 'seen_dhaka' => 182000]))->assertStatus(303);
    }

    public function test_an_ended_code_does_not_lock_out_others_and_a_wrong_one_counts_once(): void
    {
        $this->inShop(function (): void {
            Coupon::query()->create(['code' => 'OVER', 'kind' => 'taka', 'value' => 10000, 'least_total' => 0, 'active' => false]);
            Coupon::query()->create(['code' => 'EID100', 'kind' => 'taka', 'value' => 10000, 'least_total' => 0]);
        });
        $this->carry("{$this->sari->id}.1");
        foreach (range(1, 65) as $ignored) {
            $this->send('/checkout', $this->typed(['do' => 'code', 'code' => 'OVER']))->assertSee(__('shopfront.coupon.unknown', [], 'bn'));
        }
        foreach (range(1, 59) as $i) {
            $this->send('/checkout', $this->typed(['code' => "NO$i"]))->assertSee(__('shopfront.coupon.unknown', [], 'bn'));
        }
        $this->send('/checkout', $this->typed(['do' => 'code', 'code' => 'EID100']))->assertSee(__('shopfront.coupon.taken', ['sum' => '100'], 'bn'));
        $this->send('/checkout', $this->typed(['code' => 'NO60']));
        $this->send('/checkout', $this->typed(['do' => 'code', 'code' => 'EID100']))->assertSee(__('shopfront.coupon.wait', [], 'bn'));
    }

    public function test_changing_the_language_keeps_what_was_typed(): void
    {
        $this->carry("{$this->sari->id}.1");
        $this->send('/checkout', $this->typed(['do' => 'language']))->assertOk()->assertPlainCookie('lang', 'en')
            ->assertSee('Send order')->assertSee('Labonee Akter')->assertSee('House 14, Road 3, Dhanmondi');
        $this->assertSame(0, $this->inShop(fn () => Order::query()->count()));
    }

    /**
     * The bag says what is wrong with it, so every way into the checkout page leads there.
     *
     * @param  array<string, string>  $fields
     */
    #[DataProvider('waysIn')]
    public function test_a_bag_with_a_problem_never_shows_the_checkout_page(array $fields): void
    {
        foreach (['', "{$this->sari->id}.6", '999999.1'] as $bag) {
            $this->carry($bag)->send('/checkout', $this->typed($fields))->assertStatus(303)->assertRedirect(self::AT.'/basket');
        }
        $this->carry('')->send('/checkout', $this->typed(['do' => 'language']))->assertPlainCookie('lang', 'en');
    }

    /** @param array<string, string> $fields */
    #[DataProvider('waysIn')]
    public function test_an_order_that_was_made_is_shown_also_when_the_bag_is_empty(array $fields): void
    {
        $typed = $this->typed();
        $this->carry("{$this->sari->id}.1")->send('/checkout', $typed)->assertStatus(303);
        $token = $this->inShop(fn () => Order::query()->sole()->token);

        $this->carry('')->send('/checkout', [...$typed, ...$fields])->assertStatus(303)->assertRedirect(self::AT."/o/$token");
        $this->assertSame(1, $this->inShop(fn () => Order::query()->count()));
    }

    /** @return array<string, array{array<string, string>}> */
    public static function waysIn(): array
    {
        return ['language' => [['do' => 'language']], 'code' => [['do' => 'code', 'code' => 'EID']], 'half filled' => [['name' => '']], 'send' => [[]]];
    }

    public function test_a_code_that_was_taken_out_is_named_as_the_reason(): void
    {
        $this->inShop(fn () => Coupon::query()->create(['code' => 'EID100', 'kind' => 'taka', 'value' => 10000, 'least_total' => 0]));
        $this->carry("{$this->sari->id}.1");
        $this->send('/checkout', $this->typed(['code' => '', 'seen_code' => 'EID100', 'seen_dhaka' => 182000]))->assertStatus(422)
            ->assertSee(__('shopfront.refused.no_code', [], 'bn'))->assertDontSee(__('shopfront.refused.changed', [], 'bn'))->assertSee('value="192000"', false);
        foreach (['bn', 'en'] as $language) {
            foreach (['unknown', 'least', 'wait'] as $reason) {
                $this->assertMatchesRegularExpression('/[.।]$/u', __("shopfront.coupon.$reason", [], $language));
            }
        }
    }

    public function test_a_full_bag_says_so(): void
    {
        $bag = implode('-', array_map(fn (int $id) => "$id.1", $this->inShop(fn () => array_map(fn (int $i) => $this->thing("Thing $i")->id, range(1, 20)))));
        $this->carry($bag);
        $this->send('/basket', ['variant' => $this->sari->id, 'now' => '1'])->assertRedirect(self::AT.'/basket?full=1');
        $this->look('/basket?full=1')->assertOk()->assertSee(__('shopfront.bag_full', ['most' => 20], 'bn'));
    }

    public function test_search_engines_get_one_right_address_and_clean_words(): void
    {
        $ids = $this->inShop(function (): array {
            $this->thing('Cup', about: 'Tea & "milk"');
            $category = Category::query()->create(['name' => 'Cups', 'position' => 1]);
            Product::query()->where('name', 'Cup')->update(['category_id' => $category->id]);
            $draft = $this->thing('Draft', status: 'draft');
            LandingPage::query()->create(['product_id' => $draft->product_id, 'slug' => 'hidden-one', 'headline' => 'Hidden', 'live' => true]);

            return [Product::query()->where('name', 'Cup')->value('id'), $category->id];
        });

        $this->look("/product/$ids[0]")->assertSee('content="Tea &amp; &quot;milk&quot;"', false);
        $this->look("/products?category=$ids[1]&junk=1")->assertSee('rel="canonical" href="'.self::AT."/products?category=$ids[1]\"", false);
        $this->look("/product/0$ids[0]")->assertNotFound();
        $this->look('/products?junk=1')->assertSee('rel="canonical" href="'.self::AT.'/products"', false);
        $this->look('/sitemap.xml')->assertOk()->assertSee("/product/$ids[0]<", false)->assertDontSee('hidden-one');
        $this->get('http://rongdhonu.poshora.test./products?q=a')->assertStatus(301)->assertRedirect(self::AT.'/products?q=a');
    }

    /** @param array<string, mixed> $wrong */
    #[DataProvider('databaseFaults')]
    public function test_a_database_error_tells_the_log_the_rule_and_no_names(array $wrong, string $code, ?string $rule): void
    {
        $log = Log::spy();
        $words = 'column 01819336200 function hall road, relation of constraint Labonee';
        try {
            $this->inShop(fn () => Order::query()->create($wrong + ['token' => str_repeat('a', 32), 'once_key' => (string) Str::uuid(), 'name' => 'Labonee Akter', 'phone' => '+8801819336200',
                'address' => $words, 'area' => 'dhaka', 'subtotal' => 5, 'discount' => 0, 'delivery' => 0, 'total' => 5, 'customer_id' => 999999]));
            $this->fail('The database took it.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('Labonee', $e->getMessage());
            report(new RuntimeException('Around it: '.$e->getMessage(), 0, $e));
        }

        $log->shouldHaveReceived('error')->once()->withArgs(function (string $message, array $about) use ($code, $rule): bool {
            $all = $message.json_encode($about);
            $this->assertStringContainsString($code, $message);
            $this->assertSame($rule, $about['name']);
            $this->assertStringContainsString('insert into', $all);
            $this->assertStringNotContainsString('Labonee', $all);
            $this->assertStringNotContainsString('1819336200', $all);

            return true;
        });
    }

    /** @return array<string, array{array<string, mixed>, string, string|null}> */
    public static function databaseFaults(): array
    {
        return [
            'too long' => [['name' => str_repeat('column 01819336200 ', 30)], '22001', null],
            'not a number' => [['delivery' => 'constraint "01819336200"'], '22P02', null],
            'broken rule' => [['delivery' => -1, 'total' => 4], '23514', 'orders_money'],
            'not there' => [['area' => 'moon'], '23514', 'orders_area'],
        ];
    }
}
