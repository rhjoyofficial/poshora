<?php

namespace App\Modules\Payments\Actions;

use App\Modules\Payments\Jobs\TellOfNumber;
use App\Modules\Payments\Models\PayNumber;
use App\Modules\Shops\Models\Shop;
use App\Support\Audit\AuditLog;
use Illuminate\Support\Facades\DB;

/** The number to which the buyers send their money. Whoever changes it gets that money, so the owner hears of it. */
final class SaveNumber
{
    public function __construct(private readonly AuditLog $audit) {}

    /** @param array{kind: string|null, number: string, holder: string|null, bank: string|null, branch: string|null, routing: string|null, charge: int, is_on: bool} $new */
    public function __invoke(Shop $shop, string $how, array $new): void
    {
        DB::transaction(function () use ($shop, $how, $new): void {
            Shop::query()->whereKey($shop->id)->lockForUpdate()->first();
            $now = PayNumber::query()->where('how', $how)->first() ?? new PayNumber(['how' => $how, 'is_on' => false]);
            $was = $now->exists ? $now->only(['number', 'kind', 'charge', 'is_on']) : null;
            $now->fill($new);
            if (! $now->isDirty()) {
                return;
            }
            // Also one that was changed while it was off and is switched on now.
            $tell = $now->is_on && $now->isDirty(['number', 'bank', 'routing', 'is_on']);
            $now->save();
            // The log says which number it was, by its end.
            $end = fn (?array $all) => $all === null ? null : ['number' => mb_substr((string) $all['number'], -4)] + $all;
            $this->audit->write('pay.number_saved', $now, $end($was), $end($now->only(['number', 'kind', 'charge', 'is_on'])) + ['how' => $how]);
            $tell && TellOfNumber::dispatch($shop->id, $how, mb_substr($now->number, -3));
        });
    }
}
