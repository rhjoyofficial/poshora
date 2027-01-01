<?php

namespace App\Modules\Woo;

use App\Modules\Catalogue\Models\Variant;
use App\Modules\Woo\Models\WooShop;
use Illuminate\Support\Facades\Cache;

/** A WooCommerce shop that exists only here, to try everything without one. Never on the real site. */
final class PracticeWoo
{
    public const ADDRESS = 'https://practice.example';

    private const DAYS = 30;

    public static function isOn(): bool
    {
        return config('poshora.woo') === 'practice' && ! app()->isProduction();
    }

    public static function is(string $address): bool
    {
        return $address === self::ADDRESS && self::isOn();
    }

    /** Sells some of our goods, one of them under another name and code, and one thing that is not ours. */
    public function open(int $shopId): void
    {
        $goods = [];
        foreach (Variant::query()->with(['level', 'product'])->where('active', true)->orderByRaw('sku is null, id')->limit(5)->get() as $i => $ours) {
            $goods[] = self::good(11 + $i, trim($ours->product->name.' '.$ours->label()), $i === 4 ? 'OLD-5' : (string) $ours->sku, max(0, ($ours->free() ?? 0) + [3, 0, -2, 5, 1][$i]));
        }
        $goods[] = self::good(30, 'Gift box', '', 12);
        $this->keep($shopId, ['goods' => $goods, 'orders' => [], 'hooks' => []]);
    }

    /** @param int|null $product null = whatever comes first */
    public function buy(int $shopId, ?int $product = null): void
    {
        $all = $this->all($shopId);
        $i = (int) array_find_key($all['goods'], fn (array $good) => $product === null ? $good['stock_quantity'] > 0 : $good['id'] === $product);
        $good = $all['goods'][$i];
        $all['goods'][$i]['stock_quantity'] = max(0, $good['stock_quantity'] - 1);
        $number = 501 + count($all['orders']);
        $all['orders'][] = [
            'id' => $number, 'number' => (string) $number, 'status' => 'processing', 'currency' => 'BDT', 'date_modified_gmt' => gmdate('Y-m-d\TH:i:s'), 'total' => '1310.00', 'shipping_total' => '60.00',
            'billing' => ['first_name' => 'Rahima', 'last_name' => 'Begum', 'address_1' => 'House 7, Road 2', 'city' => 'Mirpur', 'state' => 'BD-13', 'phone' => '0170000'.str_pad((string) ($number % 10000), 4, '0', STR_PAD_LEFT)],
            'line_items' => [['name' => $good['name'], 'product_id' => $good['id'], 'variation_id' => 0, 'quantity' => 1, 'subtotal' => '1250.00', 'sku' => $good['sku']]],
        ];
        $this->keep($shopId, $all);
    }

    public function cancel(int $shopId): void
    {
        $all = $this->all($shopId);
        $last = array_key_last($all['orders']);
        if ($last !== null) {
            $all['orders'][$last] = ['status' => 'cancelled', 'date_modified_gmt' => gmdate('Y-m-d\TH:i:s', time() + 1)] + $all['orders'][$last];
            $this->keep($shopId, $all);
        }
    }

    /**
     * @param  array<string, string|int>  $query
     * @param  array<string, mixed>|null  $body
     * @return array<mixed>|null null when there is no such thing
     */
    public function answer(WooShop $shop, string $method, string $path, array $query, ?array $body): ?array
    {
        $all = $this->all($shop->shop_id);
        if ($path === 'orders') {
            $since = (string) ($query['modified_after'] ?? '');
            $only = isset($query['include']) ? array_map(intval(...), explode(',', (string) $query['include'])) : null;
            $before = (string) ($query['modified_before'] ?? '9');
            $rows = array_values(array_filter($all['orders'], fn (array $one) => $one['date_modified_gmt'] > $since && $one['date_modified_gmt'] < $before && ($only === null || in_array($one['id'], $only, true))));
            usort($rows, fn (array $a, array $b) => (($query['order'] ?? '') === 'asc' ? 1 : -1) * (($query['orderby'] ?? '') === 'id' ? $a['id'] <=> $b['id'] : $a['date_modified_gmt'] <=> $b['date_modified_gmt']));

            return self::page($rows, $query);
        }
        if ($path === 'products') {
            return self::page($all['goods'], $query);
        }
        if ($path === 'products/batch') {
            $said = [];
            foreach (is_array($body['update'] ?? null) ? $body['update'] : [] as $one) {
                $i = array_find_key($all['goods'], fn (array $good) => $good['id'] === $one['id']);
                if ($i !== null) {
                    $all['goods'][$i]['stock_quantity'] = (int) $one['stock_quantity'];
                    $said[] = ['id' => $one['id'], 'stock_quantity' => (int) $one['stock_quantity']];
                }
            }
            $this->keep($shop->shop_id, $all);

            return ['update' => $said];
        }
        if (str_starts_with($path, 'webhooks')) {
            if ($method === 'POST') {
                $all['hooks'][] = ['id' => count($all['hooks']) + 1, 'status' => 'active'] + (array) $body;
                $this->keep($shop->shop_id, $all);
            }

            return $method === 'GET' ? $all['hooks'] : [];
        }

        return null;
    }

    /** @return array{id: int, name: string, type: string, sku: string, manage_stock: bool, stock_quantity: int} */
    private static function good(int $id, string $name, string $sku, int $pieces): array
    {
        return ['id' => $id, 'name' => $name, 'type' => 'simple', 'sku' => $sku, 'manage_stock' => true, 'stock_quantity' => $pieces];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, string|int>  $query
     * @return list<array<string, mixed>>
     */
    private static function page(array $rows, array $query): array
    {
        $most = (int) ($query['per_page'] ?? 10);

        return array_slice($rows, (int) ($query['offset'] ?? ((int) ($query['page'] ?? 1) - 1) * $most), $most);
    }

    /** @return array{goods: list<array{id: int, name: string, type: string, sku: string, manage_stock: bool, stock_quantity: int}>, orders: list<array<string, mixed>>, hooks: list<array<string, mixed>>} */
    private function all(int $shopId): array
    {
        return Cache::get("practice-woo.$shopId") ?? ['goods' => [self::good(30, 'Gift box', '', 12)], 'orders' => [], 'hooks' => []];
    }

    /** @param array<string, mixed> $all */
    private function keep(int $shopId, array $all): void
    {
        Cache::put("practice-woo.$shopId", $all, now()->addDays(self::DAYS));
    }
}
