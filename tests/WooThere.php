<?php

namespace Tests;

use App\Modules\Woo\Jobs\ReadWoo;
use App\Modules\Woo\Models\WooShop;
use App\Support\StrangerSite;
use Illuminate\Http\Client\Request as Sent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/** A WooCommerce shop that exists only in the test, joined to the shop of the test. */
trait WooThere
{
    private WooShop $woo;

    /** @var array<int, array<string, mixed>> the orders of their shop */
    private array $there = [];

    /** @var array<int, string> the code of each whole product there */
    private array $codes = [];

    /** @var array<int, int> their number of pieces, by product or by size */
    private array $stock = [];

    /** @var list<array{int, mixed}> what we sent */
    private array $puts = [];

    /** @var list<mixed> */
    private array $list = [];

    /** @var array<int, list<array<string, mixed>>> */
    private array $sizes = [];

    private int $status = 200;

    /** @var list<int> products about which their site gives no good answer */
    private array $broken = [];

    /** @var (\Closure(): void)|null what happens there right after the next answer with orders */
    private ?\Closure $then = null;

    /** From this answer with orders on their site gives no good one. */
    private ?int $silentFrom = null;

    private int $answers = 0;

    /** @var list<array<string, mixed>>|null what their site answers to every question for orders */
    private ?array $always = null;

    /** What their site says about its number of pieces, whatever we sent. */
    private ?int $says = null;

    /** An order that their site can not open, and so leaves out after it has counted it. */
    private ?int $leftOut = null;

    private bool $knowsOffset = true;

    /** @var list<array<mixed>> */
    private array $asked = [];

    /** @param array<mixed> $update */
    private function takeNumbers(array $update): mixed
    {
        $said = [];
        foreach ($update as $one) {
            $id = is_array($one) && is_int($one['id'] ?? null) ? $one['id'] : 0;
            $this->puts[] = [$id, is_array($one) ? $one['stock_quantity'] ?? null : null];
            if (array_key_exists($id, $this->stock)) {
                $this->stock[$id] = is_array($one) && is_int($one['stock_quantity'] ?? null) ? $one['stock_quantity'] : 0;
                $said[] = ['id' => $id, 'stock_quantity' => $this->says ?? $this->stock[$id]];
            } else {
                $said[] = ['id' => $id, 'error' => ['code' => 'woocommerce_rest_product_invalid_id', 'message' => 'Invalid ID.']];
            }
        }

        return Http::response(['update' => $said]);
    }

    private function openWoo(): void
    {
        $this->saree->update(['sku' => 'RED-1']);
        $this->app->bind(StrangerSite::class, fn () => new StrangerSite(fn () => ['93.184.215.14'], 0));
        Http::preventStrayRequests();
        Http::fake(fn (Sent $sent) => $this->answer($sent));
        $this->woo = WooShop::query()->create([
            'address' => 'https://old.example', 'state' => 'on', 'keys' => ['key' => 'ck_x', 'secret' => 'cs_x'], 'back_hash' => str_repeat('b', 64), 'back_until' => now(),
            'door' => str_repeat('d', 40), 'door_hash' => hash('sha256', str_repeat('d', 40)), 'door_secret' => 's', 'first_after' => 100,
        ]);
        WooShop::query()->update(['next_at' => DB::raw("now() + interval '9 minutes'")]);
    }

    /**
     * @param  array<string, mixed>  $more
     * @return array<string, mixed>
     */
    private static function line(int $pieces, string $sum, array $more = []): array
    {
        return $more + ['id' => 1, 'name' => 'Red', 'product_id' => 7, 'variation_id' => 0, 'quantity' => $pieces, 'subtotal' => $sum, 'subtotal_tax' => '0.00', 'total' => $sum, 'total_tax' => '0.00', 'sku' => 'RED-1'];
    }

    /**
     * @param  array<string, mixed>  $more
     * @return array<string, mixed>
     */
    private function person1(array $more = []): array
    {
        return $more + ['first_name' => 'Rahima', 'last_name' => 'Begum', 'address_1' => 'House 7, Road 2', 'address_2' => '', 'city' => 'Dhaka', 'state' => 'BD-13', 'phone' => '01819-336200', 'email' => 'r@example.com'];
    }

    /** @param array<string, mixed> $more */
    private function sells(int $number, array $more = []): void
    {
        $this->there[$number] = $more + [
            'id' => $number, 'number' => "#$number", 'status' => 'processing', 'currency' => 'BDT', 'date_paid_gmt' => null, 'date_modified_gmt' => '2027-03-20T05:00:00',
            'total' => '1020.00', 'shipping_total' => '120.00', 'shipping_tax' => '0.00', 'customer_note' => '', 'billing' => $this->person1(), 'shipping' => ['first_name' => '', 'address_1' => ''],
            'line_items' => [self::line(2, '900.00')], 'fee_lines' => [],
        ];
    }

    private function read(): void
    {
        app()->call([new ReadWoo($this->shop->id, $this->woo->id), 'handle']);
        $this->enter();
    }

    private function answer(Sent $sent): mixed
    {
        parse_str((string) parse_url($sent->url(), PHP_URL_QUERY), $with);
        $path = (string) parse_url($sent->url(), PHP_URL_PATH);
        if ($sent->method() === 'POST') {
            if (preg_match('~/products/(\d+)/variations/batch$~', $path, $of) === 1 && in_array((int) $of[1], $this->broken, true)) {
                return Http::response('', 500);
            }

            $update = is_array($sent->data()['update'] ?? null) ? $sent->data()['update'] : [];
            if (array_intersect(array_column($update, 'id'), $this->broken) !== []) {
                return Http::response('', 500);
            }

            return $this->takeNumbers($update);
        }
        if (str_ends_with($path, '/products')) {
            return Http::response(array_slice($this->list, ((int) ($with['page'] ?? 1) - 1) * 10, 10));
        }
        if (str_ends_with($path, '/variations')) {
            return Http::response($this->sizes[(int) basename(dirname($path))] ?? []);
        }
        if (str_contains($path, '/products/')) {
            if (in_array((int) basename($path), $this->broken, true)) {
                return Http::response('', 500);
            }

            return Http::response(['id' => 1, 'sku' => $this->codes[(int) basename($path)] ?? '']);
        }
        $this->asked[] = $with;
        if ($this->always !== null) {
            return Http::response($this->always);
        }
        $found = $this->there;
        if (is_string($with['include'] ?? null)) {
            $found = array_intersect_key($found, array_flip(explode(',', $with['include'])));
        }
        $since = is_string($with['modified_after'] ?? null) ? $with['modified_after'] : '';
        $before = is_string($with['modified_before'] ?? null) ? $with['modified_before'] : '9';
        $found = array_filter($found, fn (array $one) => $one['date_modified_gmt'] > $since && $one['date_modified_gmt'] < $before);
        $byNumber = ($with['orderby'] ?? '') === 'id';
        $down = ($with['order'] ?? '') === 'desc' ? -1 : 1;
        uasort($found, fn (array $a, array $b) => $down * ($byNumber ? $a['id'] <=> $b['id'] : [$a['date_modified_gmt'], $a['id']] <=> [$b['date_modified_gmt'], $b['id']]));
        $from = $this->knowsOffset && is_numeric($with['offset'] ?? null) ? (int) $with['offset'] : 0;

        if ($this->silentFrom !== null && ++$this->answers >= $this->silentFrom) {
            return Http::response('', 503);
        }

        $answer = Http::response(array_values(array_filter(array_slice(array_values($found), $from, 50), fn (array $one) => $one['id'] !== $this->leftOut)), $this->status, ['X-WP-Total' => (string) count($found)]);
        [$then, $this->then] = [$this->then, null];
        $then === null || $then();

        return $answer;
    }
}
