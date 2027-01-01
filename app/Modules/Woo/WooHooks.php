<?php

namespace App\Modules\Woo;

use App\Modules\Woo\Models\WooShop;

/** The messages that their shop sends us when something happens to an order. */
final class WooHooks
{
    private const TOPICS = ['order.created', 'order.updated'];

    public function __construct(private readonly WooLine $line) {}

    /**
     * Each topic once. One that their shop switched off, because we did not answer for a while, is switched on.
     *
     * @throws WooFailed
     */
    public function set(WooShop $shop): void
    {
        $there = $this->ours($shop);
        foreach (self::TOPICS as $topic) {
            $one = array_find($there, fn (array $hook) => $hook['topic'] === $topic);
            if ($one === null) {
                $this->line->ask($shop, 'POST', 'webhooks', body: [
                    'name' => config('poshora.company.name'), 'topic' => $topic, 'delivery_url' => $shop->doorAddress(), 'secret' => $shop->door_secret, 'status' => 'active',
                ]);
            } elseif ($one['status'] !== 'active') {
                $this->line->ask($shop, 'PUT', 'webhooks/'.$one['id'], body: ['status' => 'active']);
            }
        }
    }

    /** @throws WooFailed */
    public function remove(WooShop $shop, float $until): void
    {
        $this->line->until($until);
        foreach ($this->ours($shop) as $hook) {
            $this->line->ask($shop, 'DELETE', 'webhooks/'.$hook['id'], ['force' => 'true']);
        }
    }

    /**
     * @return list<array{id: int, topic: mixed, status: mixed}>
     *
     * @throws WooFailed
     */
    private function ours(WooShop $shop): array
    {
        $ours = [];
        foreach ($this->line->ask($shop, 'GET', 'webhooks', ['per_page' => 100]) as $hook) {
            if (is_array($hook) && is_int($hook['id'] ?? null) && ($hook['delivery_url'] ?? null) === $shop->doorAddress()) {
                $ours[] = ['id' => $hook['id'], 'topic' => $hook['topic'] ?? null, 'status' => $hook['status'] ?? null];
            }
        }

        return $ours;
    }
}
