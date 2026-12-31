<?php

namespace App\Modules\Returns\Http;

use App\Http\Controllers\Controller;
use App\Modules\Orders\Models\Order;
use App\Modules\Returns\Actions\AskReturn;
use App\Modules\Returns\Models\ReturnRequest;
use App\Modules\Returns\PrivatePhotos;
use App\Modules\Returns\ReturnRefused;
use App\Modules\Shopfront\ShopPage;
use App\Support\Counter;
use App\Support\Phone;
use App\Support\Typed;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/** The page where a buyer asks to give something back. Whoever has the link of the order may ask. */
final class AskController extends Controller
{
    private const TRIES_AN_HOUR = 20;

    public function show(ShopPage $page, string $token): Response|RedirectResponse
    {
        $order = $this->order($token);

        return AskReturn::may($order, $page->front) ? $this->form($page, $order) : redirect("/o/$token#asked");
    }

    public function send(Request $request, ShopPage $page, string $token, AskReturn $ask, PrivatePhotos $photos): Response|RedirectResponse
    {
        $order = $this->order($token);
        $away = redirect("/o/$token#asked", 303);
        if (! AskReturn::may($order, $page->front)) {
            return $away;
        }
        abort_if(Counter::hit("ask-return:$order->id", 3600) > self::TRIES_AN_HOUR, 429);

        $typed = $this->typed($request, $order);
        $files = array_values(array_filter(Arr::flatten(Arr::wrap($request->file('photos'))), fn (mixed $file) => $file instanceof UploadedFile));
        $problems = $this->problems($typed, $files);
        if ($problems !== []) {
            return $this->form($page, $order, $typed, $problems, $files !== []);
        }

        // Opening photos takes memory, so for one order that happens one at a time.
        $lock = Cache::lock("ask-return:$order->id:now", 60);
        abort_unless((bool) $lock->get(), 429);
        try {
            $photos->keep($files, fn (array $names) => $ask($order->id, $typed['kind'], $typed['reason'], $typed['body'] ?: null, array_filter($typed['pieces']), $names));
        } catch (ReturnRefused $e) {
            return $e->reason === 'step' ? $away : $this->form($page, $order, $typed, [$e->reason === 'photo' ? 'photos' : 'pieces' => __("returns.ask.$e->reason")], $files !== []);
        } finally {
            $lock->release();
        }

        return $away;
    }

    private function order(string $token): Order
    {
        return Order::query()->with('lines')->where('token', $token)->first() ?? abort(404);
    }

    /** @return array{kind: string, reason: string, body: string, pieces: array<int, int>} */
    private function typed(Request $request, Order $order): array
    {
        $given = $request->input('pieces');
        $pieces = [];
        foreach (array_keys($order->pieces()) as $id) {
            $count = is_array($given) && is_string($given[$id] ?? null) ? Phone::latinDigits($given[$id]) : '';
            $pieces[$id] = preg_match('/^\d{1,7}$/D', $count) === 1 ? (int) $count : 0;
        }
        $one = fn (string $name, array $of) => in_array(Typed::text($request, $name), $of, true) ? Typed::text($request, $name) : '';

        return ['kind' => $one('kind', ReturnRequest::KINDS), 'reason' => $one('reason', ReturnRequest::REASONS), 'body' => Str::limit(Typed::text($request, 'body'), 300, ''), 'pieces' => $pieces];
    }

    /**
     * @param  array{kind: string, reason: string, body: string, pieces: array<int, int>}  $typed
     * @param  list<UploadedFile>  $files
     * @return array<string, string>
     */
    private function problems(array $typed, array $files): array
    {
        return array_filter([
            'pieces' => array_filter($typed['pieces']) === [] ? __('returns.ask.pieces') : '',
            'kind' => $typed['kind'] === '' ? __('returns.ask.kind') : '',
            'reason' => $typed['reason'] === '' ? __('returns.ask.reason') : '',
            'body' => $typed['reason'] === 'other' && $typed['body'] === '' ? __('returns.ask.body') : '',
            'photos' => count($files) > PrivatePhotos::MOST ? __('returns.ask.too_many', ['most' => PrivatePhotos::MOST]) : '',
        ]);
    }

    /**
     * @param  array{kind: string, reason: string, body: string, pieces: array<int, int>}|null  $typed
     * @param  array<string, string>  $problems
     */
    private function form(ShopPage $page, Order $order, ?array $typed = null, array $problems = [], bool $again = false): Response
    {
        $sold = array_filter($order->kept());
        // With one piece there is nothing to choose.
        $typed ??= ['kind' => '', 'reason' => '', 'body' => '', 'pieces' => array_map(fn (int $count) => array_sum($sold) === 1 ? $count : 0, $sold)];

        return $page->show('ask', ['order' => $order, 'sold' => $sold, 'typed' => $typed, 'problems' => $problems, 'again' => $again, 'hidden' => true], $problems === [] ? 200 : 422);
    }
}
