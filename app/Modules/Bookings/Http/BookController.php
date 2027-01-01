<?php

namespace App\Modules\Bookings\Http;

use App\Http\Controllers\Controller;
use App\Modules\Bookings\Booking;
use App\Modules\Bookings\TakeBooking;
use App\Modules\Shopfront\ShopPage;
use App\Support\Counter;
use App\Support\Day;
use App\Support\Network;
use App\Support\Phone;
use App\Support\Typed;
use App\Support\Words;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/** The form with which a visitor asks for a table, a seat or an appointment. */
final class BookController extends Controller
{
    /** From one address. Many phones can stand behind one, so it is not tight. */
    private const AN_HOUR = 20;

    private const A_DAY = 120;

    /**
     * From one address for the same number and day: as many as the shop can read. It never depends on what came
     * from other addresses, or anybody could find out by trying whether a number is on the list.
     */
    private const THE_SAME = 4;

    /** From one address for the same number, whatever the day. */
    private const ONE_NUMBER = 8;

    /** From everybody together. Far above what one person gets to, or that one could shut the form for all others. */
    private const A_SHOP = 3000;

    public function show(ShopPage $page): Response
    {
        return $this->form($page, self::empty());
    }

    public function done(ShopPage $page): Response
    {
        return $page->show('booked', ['hidden' => true]);
    }

    public function send(Request $request, ShopPage $page, TakeBooking $take): Response|RedirectResponse
    {
        $form = $page->front->form() ?? abort(404);
        $typed = self::typed($request);
        // Changing the language here keeps what was typed.
        if ($request->input('do') === 'language') {
            app()->setLocale(app()->getLocale() === 'bn' ? 'en' : 'bn');

            return $this->form($page, $typed)->withCookie(ShopPage::cookie('lang', app()->getLocale(), ShopPage::A_YEAR));
        }
        if ($page->preview) {
            return $this->form($page, $typed, ['top' => __('shopfront.book.preview')], 422);
        }
        $ask = $form['ask'];
        $people = preg_match('/^[1-9]\d{0,2}$/D', Phone::latinDigits($typed['people'])) === 1 ? (int) Phone::latinDigits($typed['people']) : null;
        $now = Carbon::now('Asia/Dhaka');
        $today = $now->format('Y-m-d');
        $problems = array_filter([
            'name' => preg_match('/[\p{L}\p{N}]/u', $typed['name']) !== 1 ? __('shopfront.need.name') : '',
            'phone' => Phone::normalise($typed['phone']) === null ? __('shopfront.need.phone') : '',
            'day' => match (true) {
                ! in_array('date', $ask, true) => '',
                Day::start($typed['day']) === null => __('shopfront.book.need.day'),
                $typed['day'] < $today || $typed['day'] > Booking::lastDay() => __('shopfront.book.need.day_range'),
                default => '',
            },
            'at' => match (true) {
                ! in_array('time', $ask, true) => '',
                preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $typed['at']) !== 1 => __('shopfront.book.need.at'),
                in_array('date', $ask, true) && $typed['day'] === $today && $typed['at'] < $now->format('H:i') => __('shopfront.book.need.at_over'),
                default => '',
            },
            'people' => in_array('people', $ask, true) && $people === null ? __('shopfront.book.need.people') : '',
        ], fn (mixed $one) => $one !== '');
        if ($problems !== []) {
            return $this->form($page, $typed, $problems, 422);
        }
        $shop = $page->shop->id;
        $has = fn (string $what, mixed $value): mixed => in_array($what, $ask, true) ? $value : null;
        $phone = (string) Phone::normalise($typed['phone']);
        $from = Network::of((string) $request->ip());
        if (Counter::hit("book:$shop:$from", 3600) > self::AN_HOUR || Counter::hit("book-day:$shop:$from", 86400) > self::A_DAY
            || Counter::hit("book-same:$shop:$from:$phone:".($has('date', $typed['day']) ?? $today), 86400) > self::THE_SAME
            || Counter::hit("book-number:$shop:$from:$phone", 86400) > self::ONE_NUMBER || Counter::hit("book:$shop", 86400) > self::A_SHOP) {
            return $this->form($page, $typed, ['top' => __('shopfront.book.many')], 429);
        }

        $take([
            'title' => $form['title'], 'name' => $typed['name'], 'phone' => $phone,
            'day' => $has('date', $typed['day']), 'at_time' => $has('time', $typed['at']), 'people' => $has('people', $people), 'message' => $has('message', $typed['message'] === '' ? null : $typed['message']),
        ]);

        // The same answer whether this number has written before or not.
        return redirect('/book/done', 303);
    }

    /** @return array{name: string, phone: string, day: string, at: string, people: string, message: string} */
    public static function empty(): array
    {
        return ['name' => '', 'phone' => '', 'day' => '', 'at' => '', 'people' => '', 'message' => ''];
    }

    /** @return array{name: string, phone: string, day: string, at: string, people: string, message: string} */
    private static function typed(Request $request): array
    {
        return [
            'name' => Words::cut(Typed::text($request, 'name'), 80), 'phone' => Str::limit(Typed::text($request, 'phone'), 30, ''),
            'day' => Str::limit(Typed::text($request, 'day'), 10, ''), 'at' => substr(Typed::text($request, 'at'), 0, 5), 'people' => Str::limit(Typed::text($request, 'people'), 5, ''),
            'message' => Str::limit(Words::clean(Typed::text($request, 'message'), true), 500, ''),
        ];
    }

    /**
     * @param  array<string, string>  $typed
     * @param  array<string, string>  $problems
     */
    private function form(ShopPage $page, array $typed, array $problems = [], int $status = 200): Response
    {
        return $page->show('book', ['section' => $page->front->form() ?? abort(404), 'typed' => $typed, 'problems' => $problems] + ($status === 200 ? [] : ['hidden' => true]), $status);
    }
}
