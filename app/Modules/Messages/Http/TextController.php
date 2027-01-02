<?php

namespace App\Modules\Messages\Http;

use App\Http\Controllers\Controller;
use App\Modules\Balance\Wallet;
use App\Modules\Couriers\Models\Parcel;
use App\Modules\Messages\Actions\SendNews;
use App\Modules\Messages\AutoNews;
use App\Modules\Messages\Enums\News;
use App\Modules\Messages\Models\MessageText;
use App\Modules\Messages\Models\NoMessage;
use App\Modules\Messages\Parts;
use App\Modules\Messages\Wording;
use App\Modules\Orders\Models\Order;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Shops\Enums\Permission;
use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use App\Support\Audit\AuditLog;
use App\Support\Phone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** The words of the messages, shown with a real order filled in. */
final class TextController extends Controller
{
    /** The longest name among these decides what is shown, so the price of a message is no surprise. */
    private const LOOK_AT = 20;

    public function show(Request $request, Shop $shop): Response
    {
        $words = Wording::all();

        return Inertia::render('messages/texts', [
            'words' => $words, 'auto' => $auto = AutoNews::all(), 'price' => Wallet::price('sms'), 'seen' => self::sign($words, $auto), 'tries' => $this->tries($words, $shop, $request),
            'places' => array_combine(array_column(News::cases(), 'value'), array_map(fn (News $news) => $news->places(), News::cases())),
            'usual' => array_combine(array_column(News::cases(), 'value'), array_map(Wording::usual(...), News::cases())),
            'silent' => NoMessage::query()->count(), 'left' => SendNews::left(),
        ]);
    }

    /** Answers while somebody types. */
    public function try(Request $request, Shop $shop): JsonResponse
    {
        return response()->json(['tries' => $this->tries($this->read($request), $shop, $request)]);
    }

    public function save(Request $request, Shop $shop, AuditLog $audit): RedirectResponse
    {
        $words = $this->read($request);
        $auto = array_map(boolval(...), $request->validate(['auto' => ['required', 'array:'.implode(',', array_column(News::cases(), 'value'))], 'auto.*' => ['boolean']])['auto']);
        $wrong = [];
        foreach (News::cases() as $news) {
            $why = Wording::wrong($news, $words[$news->value]);
            if ($why !== null) {
                $wrong["words.$news->value"] = $this->say($news, $why);
            }
        }
        if ($wrong !== []) {
            throw ValidationException::withMessages($wrong);
        }

        DB::transaction(function () use ($request, $shop, $words, $auto, $audit): void {
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ["words $shop->id"]);
            $before = Wording::all();
            $was = AutoNews::all();
            if ($request->input('seen') !== self::sign($before, $was)) {
                throw ValidationException::withMessages(['seen' => __('seller.changed_by_other')]);
            }

            $changed = array_keys(array_diff_assoc($words, $before));
            foreach ($changed as $news) {
                // A text as we wrote it is not kept, so the shop gets a better one when we write one.
                $words[$news] === Wording::usual(News::from($news))
                    ? MessageText::query()->where('news', $news)->delete()
                    : MessageText::query()->updateOrCreate(['news' => $news], ['text' => $words[$news]]);
            }
            if ($changed !== []) {
                $audit->write('messages.changed', null, array_intersect_key($before, array_flip($changed)), array_intersect_key($words, array_flip($changed)));
            }
            $turned = array_diff_assoc($auto, $was);
            foreach ($turned as $news => $on) {
                AutoNews::turn($shop->id, News::from($news), $on);
            }
            $turned === [] ?: $audit->write('messages.auto', null, array_intersect_key($was, $turned), $turned);
        });

        return back()->with('note', __('messages.saved'));
    }

    /** @return array<string, string> news => text, the usual one where nothing was typed */
    private function read(Request $request): array
    {
        $names = [];
        foreach (News::cases() as $news) {
            $names["words.$news->value"] = __("ui.sms.news.$news->value");
        }
        $typed = $request->validate(['words' => ['required', 'array'], ...array_fill_keys(array_keys($names), ['nullable', 'string', 'max:'.Wording::LONGEST])], attributes: $names)['words'] ?? [];

        $words = [];
        foreach (News::cases() as $news) {
            $text = trim((string) ($typed[$news->value] ?? ''));
            $words[$news->value] = $text === '' ? Wording::usual($news) : $text;
        }

        return $words;
    }

    /**
     * @param  array<string, string>  $words
     * @return array<string, array{text: string, signs: int, parts: int, why: string|null}>
     */
    private function tries(array $words, Shop $shop, Request $request): array
    {
        $front = ShopFront::mine();
        $phone = $front->shown('phone');
        $code = Parcel::query()->where('state', 'booked')->whereNotNull('code')->orderByDesc('id')->value('code') ?? 'SFR260102ST7J9K';
        $member = $request->attributes->get('member');
        // Names and orders are only for those who work with orders.
        $orders = $member instanceof Member && $member->may(Permission::Orders) ? Order::query()->orderByDesc('id')->limit(self::LOOK_AT)->get() : new Collection;
        if ($orders->isEmpty()) {
            $orders->push((new Order)->forceFill(['number' => 1001, 'name' => __('messages.sample_name', [], 'bn'), 'token' => str_repeat('8', 32), 'total' => 248000, 'paid' => 0]));
        }

        $tries = [];
        foreach (News::cases() as $news) {
            $longest = null;
            $unfit = null;
            foreach ($orders as $order) {
                // The link opens the order for anybody, so here it only has the right length.
                $order->token = str_repeat('8', 32);
                [$text, $unfit] = Wording::fill($words[$news->value], $news, $order, $shop, $front->delivery_outside ?: 13000, (string) $code, $phone === null ? null : Phone::local($phone));
                $size = Parts::of($text);
                if ($longest === null || $size->signs > $longest['signs']) {
                    $longest = ['text' => $text, 'signs' => $size->signs, 'parts' => $size->parts];
                }
            }
            $wrong = Wording::wrong($news, $words[$news->value]) ?? $unfit;
            $tries[$news->value] = [...$longest ?? ['text' => '', 'signs' => 0, 'parts' => 0], 'why' => $wrong === null ? null : $this->say($news, $wrong)];
        }

        return $tries;
    }

    private function say(News $news, string $why): string
    {
        return match ($why) {
            'place' => __('messages.wrong.place', ['places' => implode(' ', array_map(fn (string $place) => '{'.$place.'}', $news->places()))]),
            'link' => __('messages.wrong.link'),
            'claim' => __('messages.wrong.claim'),
            default => __("messages.why.$why"),
        };
    }

    /**
     * @param  array<string, string>  $words
     * @param  array<string, bool>  $auto
     */
    private static function sign(array $words, array $auto): string
    {
        return substr(sha1(json_encode([$words, $auto], JSON_THROW_ON_ERROR)), 0, 16);
    }
}
