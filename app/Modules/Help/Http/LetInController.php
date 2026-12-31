<?php

namespace App\Modules\Help\Http;

use App\Http\Controllers\Controller;
use App\Modules\Help\SupportLook;
use App\Modules\Shops\Models\Shop;
use App\Support\Audit\AuditLog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use stdClass;

/** The owner says for how long we may look, and can end it at any moment. */
final class LetInController extends Controller
{
    /** Which menu item a page belongs to, by the first part of its name. */
    private const PART = [
        'today' => 'today', 'orders' => 'orders', 'payouts' => 'payouts/title', 'returns' => 'returns/title', 'couriers' => 'parcel/title',
        'purchases' => 'buying/title', 'suppliers' => 'buying/title', 'accounts' => 'profit/title', 'customers' => 'customer/title', 'look' => 'look', 'preview' => 'look',
        'offers' => 'offers', 'coupons' => 'offers', 'landing' => 'offers', 'products' => 'products', 'imports' => 'products', 'bin' => 'products',
        'stock' => 'stock', 'sheets' => 'stock', 'reviews' => 'reviews/title',
    ];

    public function __construct(private readonly AuditLog $audit) {}

    public function open(Request $request, Shop $shop): RedirectResponse
    {
        $hours = (int) $request->validate(['hours' => ['required', Rule::in([1, 24])]])['hours'];
        DB::transaction(function () use ($shop, $hours): void {
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ["look $shop->id"]);
            SupportLook::query()->whereNull('ended_at')->update(['ended_at' => now()]);
            $this->audit->write('support.let_in', SupportLook::query()->create(['hours' => $hours]), null, ['hours' => $hours]);
        });

        return to_route('help', $shop)->with('note', __('help.let_in'));
    }

    public function end(Shop $shop): RedirectResponse
    {
        DB::transaction(function (): void {
            $look = SupportLook::current();
            SupportLook::query()->whereNull('ended_at')->update(['ended_at' => now()]);
            $look === null ?: $this->audit->write('support.ended', $look);
        });

        return to_route('help', $shop)->with('note', __('help.look_ended'));
    }

    /** Lines on one page of the list. */
    private const LINES = 50;

    /** The sums stand first, so a page that was opened once is not lost among a thousand others. */
    private const SUM_DAYS = 30;

    /** @return array{until: string|null, parts: array<string, int>, seen: list<array{id: int, at: string, by: string|null, page: string, part: string}>, before: string|null, after: string|null} */
    public static function state(): array
    {
        $lines = fn () => DB::table('audit_entries')->where('action', 'support.looked');
        $page = $lines()->orderByDesc('id')->selectRaw("id, created_at as at, by_name as by, after->>'page' as page, after->>'name' as name")->simplePaginate(self::LINES, pageName: 'seen');
        $parts = [];
        foreach ($lines()->where('created_at', '>', now()->subDays(self::SUM_DAYS))->selectRaw("after->>'name' as name, count(*) as times")->groupBy('name')->get() as $row) {
            $part = self::part((string) $row->name);
            $parts[$part] = ($parts[$part] ?? 0) + (int) $row->times;
        }
        arsort($parts);

        return [
            'until' => SupportLook::current()?->until->toIso8601String(),
            'parts' => $parts,
            'seen' => array_values(array_map(fn (stdClass $row) => [
                'id' => (int) $row->id, 'at' => (string) $row->at, 'by' => $row->by, 'page' => (string) $row->page, 'part' => self::part((string) $row->name),
            ], $page->items())),
            'before' => $page->previousPageUrl(), 'after' => $page->nextPageUrl(),
        ];
    }

    private static function part(string $name): string
    {
        return self::PART[explode('.', $name)[0]] ?? 'settings';
    }
}
