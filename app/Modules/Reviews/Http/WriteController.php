<?php

namespace App\Modules\Reviews\Http;

use App\Http\Controllers\Controller;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Orders\Models\Order;
use App\Modules\Returns\PrivatePhotos;
use App\Modules\Returns\ReturnRefused;
use App\Modules\Reviews\Review;
use App\Modules\Reviews\WriteReview;
use App\Modules\Shopfront\ShopPage;
use App\Support\Counter;
use App\Support\Typed;
use App\Support\Words;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use IntlChar;
use Normalizer;

/** Where a buyer says how it was. Only the link of the order leads here. */
final class WriteController extends Controller
{
    private const TRIES_AN_HOUR = 20;

    /** Words before a name that are no name yet. */
    private const TITLES = ['md', 'md.', 'mohammad', 'mohammed', 'mst', 'mst.', 'most.', 'mrs', 'mrs.', 'mr', 'mr.', 'মোঃ', 'মো:', 'মো.', 'মোহাম্মদ', 'মোছাঃ', 'মোছা:', 'মোছাম্মৎ', 'মিসেস', 'মিস'];

    public function show(ShopPage $page, string $token, string $product): Response|RedirectResponse
    {
        [$order, $about] = $this->what($token, (int) $product);

        return $about === null ? redirect("/o/$token#review") : $this->form($page, $order, $about);
    }

    public function send(Request $request, ShopPage $page, string $token, string $product, WriteReview $write, PrivatePhotos $photos): Response|RedirectResponse
    {
        [$order, $about] = $this->what($token, (int) $product);
        $away = redirect("/o/$token#review", 303);
        if ($about === null) {
            return $away;
        }
        abort_if(Counter::hit("review:$order->id", 3600) > self::TRIES_AN_HOUR, 429);

        $typed = [
            'stars' => preg_match('/^[1-5]$/D', Typed::text($request, 'stars')) === 1 ? (int) Typed::text($request, 'stars') : 0,
            'name' => Words::cut(Typed::text($request, 'name'), 40), 'body' => Str::limit(Typed::text($request, 'body'), Review::LONGEST, ''),
        ];
        $files = array_values(array_filter(Arr::flatten(Arr::wrap($request->file('photos'))), fn (mixed $file) => $file instanceof UploadedFile));
        $problems = array_filter([
            'stars' => $typed['stars'] === 0 ? __('shopfront.review.pick') : '',
            // A phone number in a name or a text would stand on an open page.
            'name' => match (true) {
                $typed['name'] === '' => __('shopfront.review.no_name'),
                self::tellsNumber($typed['name']) => __('shopfront.review.number'),
                default => '',
            },
            'body' => self::tellsNumber($typed['body']) ? __('shopfront.review.number') : '',
            'photos' => count($files) > PrivatePhotos::MOST ? __('returns.ask.too_many', ['most' => PrivatePhotos::MOST]) : '',
        ]);
        if ($problems !== []) {
            return $this->form($page, $order, $about, $typed, $problems, $files !== []);
        }

        // Opening photos takes memory, so for one order that happens one at a time.
        $lock = Cache::lock("review:$order->id:now", 60);
        abort_unless((bool) $lock->get(), 429);
        try {
            $photos->keep($files, function (array $names) use ($write, $order, $about, $typed): void {
                // Sent twice: the photos of the second one go again.
                $write($order, $about, $typed['stars'], $typed['name'], $typed['body'] ?: null, $names) ?? throw new ReturnRefused('done');
            });
        } catch (ReturnRefused $e) {
            return $e->reason === 'photo' ? $this->form($page, $order, $about, $typed, ['photos' => __('returns.ask.photo')], true) : $away;
        } finally {
            $lock->release();
        }

        return $away;
    }

    /** A picture that a buyer put in a review everybody can read. */
    public function photo(PrivatePhotos $photos, string $review, string $which): Response
    {
        $name = Review::query()->where('state', 'shown')->findOrFail((int) $review)->photos[(int) $which] ?? abort(404);

        return response($photos->read($name) ?? abort(404), 200, ['Content-Type' => 'image/webp', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'public, max-age=3600']);
    }

    /** @return array{Order, Product|null} */
    private function what(string $token, int $product): array
    {
        $order = Order::query()->with('lines')->where('token', $token)->first() ?? abort(404);

        return [$order, WriteReview::open($order)->get($product)];
    }

    /**
     * @param  array{stars: int, name: string, body: string}|null  $typed
     * @param  array<string, string>  $problems
     */
    private function form(ShopPage $page, Order $order, Product $about, ?array $typed = null, array $problems = [], bool $again = false): Response
    {
        $typed ??= ['stars' => 0, 'name' => self::firstName($order->name), 'body' => ''];

        return $page->show('review', ['order' => $order, 'about' => $about, 'typed' => $typed, 'problems' => $problems, 'again' => $again, 'hidden' => true], $problems === [] ? 200 : 422);
    }

    private static function firstName(string $name): string
    {
        $words = preg_split('/\s+/u', trim($name)) ?: [];
        $rest = array_values(array_filter($words, fn (string $word) => ! in_array(mb_strtolower($word), self::TITLES, true)));

        return Words::cut(($rest[0] ?? $words[0] ?? ''), 40);
    }

    private static function tellsNumber(string $text): bool
    {
        // Wide digits, signs nobody sees and anything short between two digits hide nothing. A text that cannot be read counts as one with a number.
        $plain = Normalizer::normalize($text, Normalizer::FORM_KC);
        $plain = $plain === false ? null : preg_replace_callback('/\p{Nd}/u', fn (array $one) => (string) IntlChar::charDigitValue($one[0]), (string) preg_replace('/[\p{Cf}\x{115F}\x{1160}\x{3164}]/u', '', $plain));

        if ($plain === null) {
            return true;
        }
        // A mobile number of here is one in any disguise: any signs, or an x, may stand between its digits.
        // Days are none, an O in front of a number is meant as a zero, and "5.0! 1500 + 1350 = 2850" are stars and prices:
        // no digit stands before them and only groups of three or four digits follow. What they hide without that zero is looked for further down.
        $plain = (string) preg_replace(['#(?<!\d)(?:0?[1-9]|[12]\d|3[01])[./-](?:0?[1-9]|1[0-2])[./-]20\d\d(?!\d)#', '/[oO](?=1[3-9])/',
            '/(?:^|\p{L})[^\p{L}\p{Nd}]*\K[0-5][.,]0(?=(?:[^\p{Nd}]+\p{Nd}{3,4}(?!\p{Nd})){3}|(?:[^\p{Nd}]+\p{Nd}{3,4}(?!\p{Nd})){1,2}[^\p{Nd}]*$)/u'], ['day', '0', 'stars'], $plain);
        $gap = '(?:[^\p{L}\p{Nd}]|[xX])*+';
        if (preg_match("/(?<!\\p{Nd})(?:(?:00$gap)?8{$gap}8$gap)?0{$gap}1{$gap}[3-9](?:$gap\\p{Nd}){8}/u", $plain) !== 0) {
            return true;
        }
        // "Sizes 38 40 42 44", "paid 1200, 1500", a day and an order number are none. A long row of digits is, and so is a shorter one that begins like a number to call.
        $days = (string) preg_replace('#(?<!\d)(?:0?[1-9]|[12]\d|3[01])[./-](?:0?[1-9]|1[0-2])[./-]\d\d(?!\d)#', 'day', $plain);
        // A digit written in front does not hide it: "5017-12345678". A row of years is none.
        $glued = (string) preg_replace('#(?<!\d)(?:(?:19|20)\d\d[^\p{L}\d]+)+(?:19|20)\d\d(?!\d)#u', 'years', $plain);
        if (preg_match("/01[3-9](?:$gap\\p{Nd}){8}/u", $glued) !== 0) {
            return true;
        }
        // Without its zero, "1712-345678", or cut in front of it, "50 1712-345678". More than three gaps are a row
        // of sizes (14 16 18 20 22), and a comma with a space, a plus or an equals sign stands between prices.
        $cut = '(?:(?!,\s)[^\p{L}\p{Nd}+=]|[xX])*+';
        preg_match_all("/(?:(?<!\\p{Nd})|0(?=[^\\p{Nd}]))$cut(1{$cut}[3-9](?:$cut\\p{Nd}){8})(?!\\p{Nd})/u", $glued, $found);
        foreach ($found[1] as $one) {
            if (preg_match_all('/[^\p{Nd}]+/u', $one) <= 3) {
                return true;
            }
        }

        preg_match_all('/(?:\+|(?<!\p{Nd})(?:0|880))(?:[ .()-]{0,2}\p{Nd}){8,}/u', $days, $found);
        foreach ($found[0] as $one) {
            // 0-3 3-6 6-9 9-12 months.
            if (preg_match_all('/\p{Nd}[^\p{Nd}]+(?=\p{Nd})/u', $one) <= 3) {
                return true;
            }
        }

        return preg_match('/(?<!\p{Nd})\p{Nd}{10,}/u', $days) !== 0;
    }
}
