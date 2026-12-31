<?php

namespace App\Modules\Shopfront;

use App\Modules\Balance\Wallet;
use App\Modules\Design\Credits;
use App\Modules\Design\Models\Offer;
use App\Modules\Design\Models\Turn;
use App\Modules\Shops\Enums\Permission;
use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use App\Modules\Writing\Writer;
use Illuminate\Support\Collection;

/** The chat on the look page, in the words of the person who reads it and with what this person may see. */
final class Chat
{
    private const TURNS = 20;

    /** The page with the same numbers, and the right it takes to open it. */
    private const PAGES = [
        'ask.delivered' => ['accounts', Permission::Costs], 'ask.left' => ['accounts', Permission::Costs], 'ask.best' => ['accounts.products', Permission::Costs],
        'ask.low' => ['stock', Permission::Products], 'ask.owed' => ['payouts', Permission::CourierMoney],
    ];

    public function __construct(private readonly Writer $writer, private readonly Credits $credits) {}

    /** @return array<string, mixed>|null */
    public function view(Member $reader, Shop $shop): ?array
    {
        if (! $this->writer->isThere()) {
            return null;
        }
        $turns = Turn::query()->where('way', 'chat')->orderByDesc('id')->limit(self::TURNS)->get()->reverse();
        $offers = $reader->may(Permission::Products)
            ? Offer::query()->with(['product', 'variant'])->whereIn('turn_id', $turns->modelKeys())->orderBy('id')->get()->groupBy('turn_id')
            : new Collection;

        return [
            'left' => $this->credits->balance(), 'most' => $this->credits->most(), 'free' => $free = $this->credits->free(), 'price' => Wallet::price('wish'),
            'until' => $free > 0 ? $this->credits->freeUntil()?->toIso8601String() : null,
            'turns' => array_values($turns->map(fn (Turn $one) => [
                'id' => $one->id, 'said' => (string) $one->said, 'by' => $one->user_id === $reader->user_id ? null : $one->by_name, 'at' => $one->created_at->toIso8601String(),
                'photo' => $one->photo !== null, 'state' => ($one->answer[0]['say'] ?? '') === 'failed.stopped' ? 'stopped' : $one->state, 'used' => $one->used,
                'lines' => array_map(fn (array $line) => $this->line($line, $reader), $one->answer),
                'page' => $this->page($one->answer, $reader, $shop),
                'offers' => $this->offers($offers->get($one->id)),
            ])->all()),
        ];
    }

    /** @param array<string, mixed> $line */
    private function line(array $line, Member $reader): string
    {
        $needs = Permission::tryFrom((string) ($line['needs'] ?? ''));
        if ($needs !== null && ! $reader->may($needs)) {
            return __('design.said.not_yours');
        }
        $with = array_map(strval(...), (array) ($line['with'] ?? []));
        isset($with['kind']) && $with['kind'] = __("ui.design.kind.{$with['kind']}");
        isset($with['when']) && $with['when'] = __("design.when.{$with['when']}");
        isset($with['look']) && $with['look'] = __("ui.look_names.{$with['look']}");

        return $line['say'] === 'no' ? __("design.refused.{$with['why']}") : __("design.said.{$line['say']}", $with);
    }

    /** @param list<array<string, mixed>> $lines */
    private function page(array $lines, Member $reader, Shop $shop): ?string
    {
        foreach ($lines as $line) {
            [$page, $needs] = self::PAGES[$line['say']] ?? [null, null];
            if ($page !== null && $needs !== null && $reader->may($needs)) {
                return route($page, $shop, false);
            }
        }

        return null;
    }

    /**
     * @param  Collection<int, Offer>|null  $offers
     * @return array{state: string, rows: list<array<string, mixed>>}|null
     */
    private function offers(?Collection $offers): ?array
    {
        $first = $offers?->first();
        if ($offers === null || $first === null) {
            return null;
        }

        return [
            'state' => $first->state === 'open' && $first->isOld() ? 'old' : $first->state,
            'rows' => array_values($offers->map(fn (Offer $one) => [
                'id' => $one->id, 'kind' => $one->kind, 'before' => $one->before, 'after' => $one->after,
                'name' => trim($one->product->name.' '.($one->variant?->label() ?? '')),
            ])->all()),
        ];
    }
}
