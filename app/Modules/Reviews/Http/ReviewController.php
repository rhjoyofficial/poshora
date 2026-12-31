<?php

namespace App\Modules\Reviews\Http;

use App\Http\Controllers\Controller;
use App\Modules\Catalogue\Claims;
use App\Modules\Returns\PrivatePhotos;
use App\Modules\Reviews\Review;
use App\Modules\Shops\Enums\Permission;
use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use App\Support\Audit\AuditLog;
use App\Support\Typed;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as Answer;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** The shop reads, answers and, for a reason, hides. */
final class ReviewController extends Controller
{
    private const PER_PAGE = 20;

    private const TABS = ['new', 'held', 'hidden', 'all'];

    public function index(Request $request): Response
    {
        $tab = Typed::text($request, 'tab');
        $tab = in_array($tab, self::TABS, true) ? $tab : 'new';
        $page = Review::query()->with(['product', 'order'])
            ->when($tab === 'new', fn ($query) => $query->where('state', 'shown')->whereNull('answer'))
            ->when(in_array($tab, ['held', 'hidden'], true), fn ($query) => $query->where('state', $tab))
            ->orderByDesc('id')->simplePaginate(self::PER_PAGE)->withQueryString();
        $seat = $request->attributes->get('member');
        $orders = $seat instanceof Member && $seat->may(Permission::Orders);

        return Inertia::render('reviews/index', [
            'tab' => $tab, 'held' => Review::query()->where('state', 'held')->count(), 'reasons' => Review::REASONS,
            'rows' => array_map(fn (Review $one) => [
                'id' => $one->id, 'stars' => $one->stars, 'name' => $one->name, 'words' => $one->words, 'photos' => array_keys($one->photos), 'state' => $one->state, 'reason' => $one->reason,
                'answer' => $one->answer, 'at' => $one->created_at->toIso8601String(), 'product' => $one->product->name, 'returned' => $one->order->state->value === 'returned',
                'claims' => $one->state === 'held' ? Claims::flat(Claims::in($one->name, $one->words)) : [],
                ...($orders ? ['order' => ['id' => $one->order_id, 'number' => $one->order->number]] : []),
            ], $page->items()),
            'before' => $page->previousPageUrl(), 'after' => $page->nextPageUrl(),
        ]);
    }

    public function answer(Request $request, Shop $shop, int $review): RedirectResponse
    {
        $data = $request->validate(['body' => ['nullable', 'string', 'max:400']]);
        $words = ($data['body'] ?? '') === '' ? null : $data['body'];
        $found = Review::query()->findOrFail($review);
        // The shop speaks here, so the same rule as for the text of a product.
        if (($claims = Claims::flat(Claims::in($words))) !== []) {
            throw ValidationException::withMessages(['body' => __('stock.review_claim', ['words' => implode(', ', $claims)])]);
        }
        $found->update(['answer' => $words]);

        return back();
    }

    public function show(Shop $shop, int $review, AuditLog $audit): RedirectResponse
    {
        return $this->turn($review, 'shown', null, $audit);
    }

    public function hide(Request $request, Shop $shop, int $review, AuditLog $audit): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', Rule::in(Review::REASONS)]], ['reason.required' => __('stock.review_why')]);

        return $this->turn($review, 'hidden', $data['reason'], $audit);
    }

    public function photo(PrivatePhotos $photos, Shop $shop, int $review, int $which): Answer
    {
        $name = Review::query()->findOrFail($review)->photos[$which] ?? abort(404);

        return response($photos->read($name) ?? abort(404), 200, ['Content-Type' => 'image/webp', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, max-age=3600']);
    }

    private function turn(int $id, string $state, ?string $reason, AuditLog $audit): RedirectResponse
    {
        $found = Review::query()->findOrFail($id);
        $before = ['state' => $found->state, 'reason' => $found->reason];
        $found->update(['state' => $state, 'reason' => $reason]);
        $audit->write('review.turned', $found, $before, ['state' => $state, 'reason' => $reason]);

        return back();
    }
}
