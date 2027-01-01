<?php

namespace App\Modules\Bookings\Http;

use App\Http\Controllers\Controller;
use App\Modules\Bookings\Booking;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Shops\Models\Shop;
use App\Support\Audit\AuditLog;
use App\Support\Phone;
use App\Support\Stamp;
use App\Support\Typed;
use App\Support\Words;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** The shop sees who asked for what, calls, and writes down what was said. */
final class BookingsController extends Controller
{
    private const PER_PAGE = 20;

    private const TABS = ['new', 'coming', 'all'];

    public function index(Request $request): Response
    {
        $waiting = Booking::waiting()->count();
        $words = Words::cut(Typed::text($request, 'q'), 60);
        $tab = Typed::text($request, 'tab');
        $tab = $words !== '' ? 'all' : (in_array($tab, self::TABS, true) ? $tab : ($waiting > 0 ? 'new' : 'coming'));
        $digits = preg_replace('/\D/', '', Phone::latinDigits($words));
        $page = match ($tab) {
            'new' => Booking::waiting()->orderByDesc('id'),
            'coming' => Booking::query()->whereIn('state', ['called', 'agreed'])// Without a day it stays until somebody says that it is done.
                ->where(fn (Builder $query) => $query->where('for_day', '>=', Carbon::now('Asia/Dhaka')->format('Y-m-d'))->orWhereNull('day'))->orderBy('for_day')->orderBy('at_time')->orderBy('id'),
            default => Booking::query()->when($words !== '', fn (Builder $query) => $query->where(fn (Builder $any) => $any
                ->where('name', 'ilike', '%'.addcslashes($words, '\\%_').'%')
                ->when(strlen((string) $digits) > 3, fn (Builder $more) => $more->orWhere('phone', 'like', '%'.ltrim((string) $digits, '0').'%'))))->orderByDesc('id'),
        };
        $page = $page->simplePaginate(self::PER_PAGE)->withQueryString();

        return Inertia::render('bookings/index', [
            'tab' => $tab, 'q' => $words, 'waiting' => $waiting, 'has_form' => ShopFront::mine()->form() !== null,
            'rows' => array_map(fn (Booking $one) => [
                'id' => $one->id, 'title' => $one->title, 'name' => $one->name, 'phone' => $one->phone, 'phone_here' => Phone::local($one->phone),
                'day' => $one->day, 'at' => $one->at_time === null ? null : substr($one->at_time, 0, 5), 'people' => $one->people, 'message' => $one->message,
                'state' => $one->state, 'wrote_again' => $one->wrote_again, 'again' => $one->again, 'not_kept' => $one->not_kept, 'note' => $one->note, 'came' => $one->created_at->toIso8601String(), 'seen' => Stamp::of($one, Booking::FIELDS),
            ], $page->items()),
            'before' => $page->previousPageUrl(), 'after' => $page->nextPageUrl(),
        ]);
    }

    public function save(Request $request, Shop $shop, int $booking, AuditLog $audit): RedirectResponse
    {
        $data = $request->validate(['state' => ['required', Rule::in(Booking::STATES)], 'note' => ['nullable', 'string', 'max:300'], 'seen' => ['required', 'string', 'max:100']]);
        DB::transaction(function () use ($data, $booking, $audit): void {
            $one = Booking::query()->lockForUpdate()->findOrFail($booking);
            Stamp::check($one, Booking::FIELDS, $data['seen']);
            $before = $one->state;
            $one->update(['state' => $data['state'], 'wrote_again' => false] + (array_key_exists('note', $data) ? ['note' => ($data['note'] ?? '') === '' ? null : $data['note']] : []));
            $before === $one->state || $audit->write('booking.changed', $one, ['state' => $before], ['state' => $one->state]);
        });

        return back();
    }

    public function drop(Shop $shop, int $booking, AuditLog $audit): RedirectResponse
    {
        $one = Booking::query()->findOrFail($booking);
        $audit->write('booking.deleted', $one, ['state' => $one->state, 'day' => $one->for_day]);
        $one->delete();

        return back();
    }
}
